<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Service;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nosto\Scheduler\Entity\Job\JobEntity;
use Nosto\Scheduler\Model\Job\JobFailureHandler;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Throwable;

class JobRecoveryService
{
    private const DISPATCH_GRACE_PERIOD = '-10 minutes';

    /**
     * Extra time for a message that can be handed out again to be picked up by a free worker.
     */
    private const REDELIVERY_MARGIN = '-10 minutes';

    private const GENERATION_INACTIVITY_PERIOD = '-30 minutes';

    private const MAX_JOBS_PER_RUN = 500;

    private const JOB_TYPE_PREFIX = 'nosto-integration%';

    private const DEFAULT_INACTIVITY_TIMEOUT_MINUTES = 60;

    /**
     * A worker can take a message and die before its job is marked as running, so the job still looks pending.
     * Redis and Doctrine transports hand that message out again only after an hour.
     */
    private const MIN_INACTIVITY_TIMEOUT_MINUTES = 60;

    private const MAX_INACTIVITY_TIMEOUT_MINUTES = 10080;

    /**
     * After this long without progress, the unfinished jobs of a sync are failed even without proof that the queue
     * moved past them, e.g. when they were the last messages of a purged queue or their job is still running.
     */
    private const ABANDONED_SYNC_TIMEOUT_MINUTES = 1440;

    private const ORPHANED_CHILD_REASON = 'The queued message of this job is missing, so the job can no longer finish.';

    private const INACTIVE_CHILD_REASON = 'The sync of this job made no progress for %d minutes and newer queued jobs already started, so its queued message is lost.';

    private const ABANDONED_CHILD_REASON = 'The sync of this job made no progress for %d minutes, so the job can no longer finish.';

    private const STUCK_PARENT_REASON = 'Creating the child jobs of this job stopped before it finished.';

    private readonly int $inactivityTimeoutMinutes;

    public function __construct(
        private readonly Connection $connection,
        private readonly JobFailureHandler $jobFailureHandler,
        private readonly QueuedJobIdProvider $queuedJobIdProvider,
        private readonly LoggerInterface $logger,
        int|string|null $inactivityTimeoutMinutes = null,
    ) {
        $timeout = filter_var($inactivityTimeoutMinutes, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => self::MIN_INACTIVITY_TIMEOUT_MINUTES,
                'max_range' => self::MAX_INACTIVITY_TIMEOUT_MINUTES,
            ],
        ]);
        if ($timeout === false) {
            if ($inactivityTimeoutMinutes !== null && $inactivityTimeoutMinutes !== '') {
                $this->logger->warning(sprintf(
                    'NOSTO_JOB_INACTIVITY_TIMEOUT_MINUTES must be a whole number from %d to %d, so %d minutes are used.',
                    self::MIN_INACTIVITY_TIMEOUT_MINUTES,
                    self::MAX_INACTIVITY_TIMEOUT_MINUTES,
                    self::DEFAULT_INACTIVITY_TIMEOUT_MINUTES,
                ));
            }
            $timeout = self::DEFAULT_INACTIVITY_TIMEOUT_MINUTES;
        }
        $this->inactivityTimeoutMinutes = $timeout;
    }

    public function recoverOrphanedJobs(): int
    {
        try {
            return $this->failOrphanedJobs();
        } catch (Throwable $e) {
            // Only the error type: a transport error message can contain the full DSN, including a password.
            $this->logger->warning(sprintf('Unable to recover orphaned Nosto jobs (%s).', $e::class));

            return 0;
        }
    }

    public function failUnfinishedJobs(string $reason): int
    {
        try {
            $totalCount = 0;
            do {
                $jobIds = $this->findUnfinishedJobIds();
                $failedCount = $this->failJobs($jobIds, $reason);
                $totalCount += $failedCount;
            } while ($failedCount > 0 && count($jobIds) === self::MAX_JOBS_PER_RUN);

            return $totalCount;
        } catch (Throwable $e) {
            $this->logger->warning(sprintf('Unable to fail unfinished Nosto jobs: %s', $e->getMessage()));

            return 0;
        }
    }

    private function failOrphanedJobs(): int
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($this->queuedJobIdProvider->isAvailable()) {
            $failedCount = $this->failJobs(
                $this->findOrphanedChildJobIds($now->modify(self::DISPATCH_GRACE_PERIOD)),
                self::ORPHANED_CHILD_REASON,
            );
        } else {
            // The queue of this transport cannot be read, so a sync that made no progress for too long, while
            // newer jobs of the same queue already started, counts as lost. After a much longer time it counts as
            // lost anyway.
            $failedCount = $this->failJobs(
                $this->findInactiveChildJobIds(
                    $now->modify(sprintf('-%d minutes', $this->inactivityTimeoutMinutes)),
                ),
                sprintf(self::INACTIVE_CHILD_REASON, $this->inactivityTimeoutMinutes),
            );
            $abandonedTimeoutMinutes = max($this->inactivityTimeoutMinutes, self::ABANDONED_SYNC_TIMEOUT_MINUTES);
            $failedCount += $this->failJobs(
                $this->findAbandonedChildJobIds($now->modify(sprintf('-%d minutes', $abandonedTimeoutMinutes))),
                sprintf(self::ABANDONED_CHILD_REASON, $abandonedTimeoutMinutes),
            );
        }
        $failedCount += $this->failJobs(
            $this->findStuckParentJobIds($now->modify(self::GENERATION_INACTIVITY_PERIOD)),
            self::STUCK_PARENT_REASON,
        );

        if ($failedCount > 0) {
            $this->logger->warning(sprintf('Marked %d orphaned Nosto jobs as failed.', $failedCount));
        }

        return $failedCount;
    }

    /**
     * @param list<string> $jobIds
     */
    private function failJobs(array $jobIds, string $reason): int
    {
        $failedCount = 0;
        foreach (array_slice($jobIds, 0, self::MAX_JOBS_PER_RUN) as $jobId) {
            if ($this->jobFailureHandler->fail($jobId, $reason)) {
                ++$failedCount;
            }
        }

        return $failedCount;
    }

    /**
     * @return list<string>
     */
    private function findOrphanedChildJobIds(DateTimeImmutable $createdBefore): array
    {
        $childJobIds = $this->fetchJobIds(
            'SELECT LOWER(HEX(`id`)) FROM `nosto_scheduler_job` '
            . 'WHERE `status` IN (:statuses) AND `type` LIKE :typePrefix AND `parent_id` IS NOT NULL '
            . 'AND `created_at` <= :createdBefore ORDER BY `created_at`',
            [
                'createdBefore' => $createdBefore->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
        );
        if ($childJobIds === []) {
            return [];
        }

        $queuedJobIds = $this->queuedJobIdProvider->getJobIds();

        return array_values(array_filter(
            $childJobIds,
            static fn (string $jobId): bool => !isset($queuedJobIds[$jobId]),
        ));
    }

    /**
     * Waiting child jobs of inactive syncs that a newer job of the same queue already overtook.
     * Running jobs are left to the abandoned check: their message was handed out, and the transport hands it out
     * again when the worker dies.
     *
     * @return list<string>
     */
    private function findInactiveChildJobIds(DateTimeImmutable $lastActivityBefore): array
    {
        $jobTypeGroups = $this->queuedJobIdProvider->getJobTypesByTransport();
        if ($jobTypeGroups === []) {
            return [];
        }

        $inactiveSyncIds = $this->findInactiveSyncIds($lastActivityBefore);
        if ($inactiveSyncIds === []) {
            return [];
        }

        $startedBefore = $lastActivityBefore->modify(self::REDELIVERY_MARGIN)
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $jobIds = [];
        foreach ($jobTypeGroups as $jobTypes) {
            // A queue hands out its messages in order. When a job that was created after this job was last queued
            // started more than the timeout plus REDELIVERY_MARGIN ago, the message of this job was handed out even
            // earlier. A message of a crashed worker had time to come back and be picked up, so it is lost, not just
            // waiting.
            // Rescheduling queues a job again and updates it, so the last update is when it was queued last.
            $jobIds = [...$jobIds, ...$this->fetchJobIds(
                'SELECT LOWER(HEX(`id`)) FROM `nosto_scheduler_job` '
                . 'WHERE `parent_id` IN (:parentIds) AND `status` = :pendingStatus AND `type` IN (:jobTypes) '
                . 'AND COALESCE(`updated_at`, `created_at`) < ('
                . 'SELECT MAX(newer.`created_at`) FROM `nosto_scheduler_job` newer '
                . 'WHERE newer.`type` IN (:jobTypes) AND newer.`parent_id` IS NOT NULL '
                . 'AND newer.`started_at` <= :startedBefore) '
                . 'ORDER BY `created_at` LIMIT ' . self::MAX_JOBS_PER_RUN,
                [
                    'parentIds' => $inactiveSyncIds,
                    'pendingStatus' => JobEntity::TYPE_PENDING,
                    'jobTypes' => $jobTypes,
                    'startedBefore' => $startedBefore,
                ],
                [
                    'parentIds' => ArrayParameterType::BINARY,
                    'jobTypes' => ArrayParameterType::STRING,
                ],
            )];
        }

        return $jobIds;
    }

    /**
     * Unfinished child jobs of syncs that made no progress for so long that they can no longer finish.
     *
     * @return list<string>
     */
    private function findAbandonedChildJobIds(DateTimeImmutable $lastActivityBefore): array
    {
        $abandonedSyncIds = $this->findInactiveSyncIds($lastActivityBefore);
        if ($abandonedSyncIds === []) {
            return [];
        }

        return $this->fetchJobIds(
            'SELECT LOWER(HEX(`id`)) FROM `nosto_scheduler_job` '
            . 'WHERE `parent_id` IN (:parentIds) AND `status` IN (:statuses) AND `type` LIKE :typePrefix '
            . 'ORDER BY `created_at` LIMIT ' . self::MAX_JOBS_PER_RUN,
            [
                'parentIds' => $abandonedSyncIds,
            ],
            [
                'parentIds' => ArrayParameterType::BINARY,
            ],
        );
    }

    /**
     * Syncs with unfinished child jobs in which no job was created or started since the given time.
     * Finishing a job is not counted, so failing jobs here does not make the sync look active again.
     *
     * @return list<string> binary ids
     */
    private function findInactiveSyncIds(DateTimeImmutable $lastActivityBefore): array
    {
        // DISTINCT keeps the derived table separate, so the progress check runs once per sync, not once per job.
        return Uuid::fromHexToBytesList($this->fetchJobIds(
            'SELECT LOWER(HEX(parent.`id`)) FROM (SELECT DISTINCT child.`parent_id` FROM `nosto_scheduler_job` child '
            . 'WHERE child.`status` IN (:statuses) AND child.`type` LIKE :typePrefix AND child.`parent_id` IS NOT NULL) unfinished '
            . 'INNER JOIN `nosto_scheduler_job` parent ON parent.`id` = unfinished.`parent_id` '
            . 'WHERE GREATEST(parent.`created_at`, COALESCE(parent.`started_at`, parent.`created_at`)) <= :lastActivityBefore '
            . 'AND NOT EXISTS (SELECT 1 FROM `nosto_scheduler_job` child WHERE child.`parent_id` = parent.`id` '
            . 'AND GREATEST(child.`created_at`, COALESCE(child.`started_at`, child.`created_at`)) > :lastActivityBefore)',
            [
                'lastActivityBefore' => $lastActivityBefore->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
        ));
    }

    /**
     * @return list<string>
     */
    private function findStuckParentJobIds(DateTimeImmutable $inactiveBefore): array
    {
        return $this->fetchJobIds(
            'SELECT LOWER(HEX(parent.`id`)) FROM `nosto_scheduler_job` parent '
            . 'WHERE parent.`status` IN (:statuses) AND parent.`type` LIKE :typePrefix '
            . 'AND parent.`parent_id` IS NULL AND parent.`child_generation_completed` = 0 '
            . 'AND COALESCE('
            . '(SELECT MAX(child.`created_at`) FROM `nosto_scheduler_job` child WHERE child.`parent_id` = parent.`id`), '
            . 'parent.`created_at`) <= :inactiveBefore '
            . 'AND NOT EXISTS (SELECT 1 FROM `nosto_scheduler_job` child '
            . 'WHERE child.`parent_id` = parent.`id` AND child.`status` IN (:statuses)) '
            . 'ORDER BY parent.`created_at`',
            [
                'inactiveBefore' => $inactiveBefore->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function findUnfinishedJobIds(): array
    {
        return $this->fetchJobIds(
            'SELECT LOWER(HEX(`id`)) FROM `nosto_scheduler_job` '
            . 'WHERE `status` IN (:statuses) AND `type` LIKE :typePrefix '
            . 'ORDER BY (`parent_id` IS NULL), `created_at` LIMIT ' . self::MAX_JOBS_PER_RUN,
        );
    }

    /**
     * @param array<string, string|list<string>> $params
     * @param array<string, ArrayParameterType> $types
     *
     * @return list<string>
     */
    private function fetchJobIds(string $query, array $params = [], array $types = []): array
    {
        return array_map(
            'strval',
            $this->connection->fetchFirstColumn(
                $query,
                $params + [
                    'statuses' => [JobEntity::TYPE_PENDING, JobEntity::TYPE_RUNNING],
                    'typePrefix' => self::JOB_TYPE_PREFIX,
                ],
                $types + [
                    'statuses' => ArrayParameterType::STRING,
                ],
            ),
        );
    }
}
