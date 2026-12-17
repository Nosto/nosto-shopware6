<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nosto\Scheduler\Model\Job\JobRunner;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Claims changelog rows for the job that dispatches their sync, so changes written after the claim
 * get a row of their own. Claims belong to a job, not a time: a redelivered message reuses them.
 */
class ChangelogClaimService
{
    private const TABLE = '`nosto_integration_entity_changelog`';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Claims up to $limit of the oldest unclaimed rows of one entity type.
     *
     * Rows another transaction holds, such as rows an import has not committed yet, are skipped
     * instead of waited on, so a long import cannot make the sync time out. They are claimed by a
     * later run once committed.
     */
    public function claimBatch(string $entityType, string $jobId, int $limit): int
    {
        return (int) $this->connection->transactional(
            static function (Connection $connection) use ($entityType, $jobId, $limit): int {
                $rowIds = $connection->fetchFirstColumn(
                    'SELECT `id` FROM ' . self::TABLE . ' '
                    . 'WHERE `entity_type` = :entityType AND `claimed_by_job_id` IS NULL '
                    . 'ORDER BY `id` LIMIT ' . max(1, $limit) . ' FOR UPDATE SKIP LOCKED',
                    [
                        'entityType' => $entityType,
                    ],
                );

                if ($rowIds === []) {
                    return 0;
                }

                return (int) $connection->executeStatement(
                    'UPDATE ' . self::TABLE . ' SET `claimed_by_job_id` = :jobId WHERE `id` IN (:rowIds)',
                    [
                        'jobId' => Uuid::fromHexToBytes($jobId),
                        'rowIds' => $rowIds,
                    ],
                    [
                        'rowIds' => ArrayParameterType::BINARY,
                    ],
                );
            },
        );
    }

    /**
     * Removes the rows the job still holds. A row another run released meanwhile may cover a newer change.
     *
     * @param list<string> $rowIds
     */
    public function deleteClaimed(array $rowIds, string $jobId): int
    {
        if ($rowIds === []) {
            return 0;
        }

        return (int) $this->connection->executeStatement(
            'DELETE FROM ' . self::TABLE . ' WHERE `id` IN (:rowIds) AND `claimed_by_job_id` = :jobId',
            [
                'rowIds' => Uuid::fromHexToBytesList($rowIds),
                'jobId' => Uuid::fromHexToBytes($jobId),
            ],
            [
                'rowIds' => ArrayParameterType::BINARY,
            ],
        );
    }

    /**
     * Hands the job's rows of one entity type back for a later run.
     */
    public function release(string $entityType, string $jobId): int
    {
        return (int) $this->connection->executeStatement(
            'UPDATE ' . self::TABLE . ' SET `claimed_by_job_id` = NULL '
            . 'WHERE `entity_type` = :entityType AND `claimed_by_job_id` = :jobId',
            [
                'jobId' => Uuid::fromHexToBytes($jobId),
                'entityType' => $entityType,
            ],
        );
    }

    /**
     * Releases rows of jobs that are finished, failed or gone, e.g. after a worker died mid-run.
     *
     * The stale jobs are found with a plain read, which takes no locks, and each is released by an
     * exact match. A single locking UPDATE over "claimed by any other job" would be a range scan,
     * which can wait on rows an open import has inserted but not committed.
     */
    public function releaseFinishedJobClaims(string $entityType, string $currentJobId): int
    {
        $staleJobIds = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT changelog.`claimed_by_job_id` FROM ' . self::TABLE . ' changelog '
            . 'WHERE changelog.`entity_type` = :entityType '
            . 'AND changelog.`claimed_by_job_id` IS NOT NULL '
            . 'AND changelog.`claimed_by_job_id` <> :currentJobId '
            . 'AND NOT EXISTS (SELECT 1 FROM `nosto_scheduler_job` job '
            . 'WHERE job.`id` = changelog.`claimed_by_job_id` AND job.`status` IN (:activeStatuses))',
            [
                'entityType' => $entityType,
                'currentJobId' => Uuid::fromHexToBytes($currentJobId),
                'activeStatuses' => JobRunner::NOT_FINISHED_STATUSES,
            ],
            [
                'activeStatuses' => ArrayParameterType::STRING,
            ],
        );

        $released = 0;
        foreach ($staleJobIds as $staleJobId) {
            $released += $this->release($entityType, Uuid::fromBytesToHex($staleJobId));
        }

        return $released;
    }
}
