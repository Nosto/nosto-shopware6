<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Service\ChangelogClaimService;
use Nosto\Scheduler\Entity\Job\JobEntity;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Uuid\Uuid;

final class ChangelogClaimServiceTest extends TestCase
{
    /**
     * Rows locked by another transaction, e.g. an import that has not committed, are skipped rather
     * than waited on. The selected rows stay locked until the claim commits.
     */
    public function testClaimBatchClaimsTheOldestUnclaimedRowsItCanLock(): void
    {
        $jobId = Uuid::randomHex();
        $rowIds = [random_bytes(16), random_bytes(16)];
        $connection = $this->transactionalConnection();
        $connection->expects($this->once())
            ->method('fetchFirstColumn')
            ->with(
                $this->callback(static function (string $sql): bool {
                    self::assertStringContainsString('`claimed_by_job_id` IS NULL', $sql);
                    self::assertStringContainsString('ORDER BY `id` LIMIT 100 FOR UPDATE SKIP LOCKED', $sql);

                    return true;
                }),
                [
                    'entityType' => 'product',
                ],
            )
            ->willReturn($rowIds);
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                'UPDATE `nosto_integration_entity_changelog` SET `claimed_by_job_id` = :jobId WHERE `id` IN (:rowIds)',
                [
                    'jobId' => Uuid::fromHexToBytes($jobId),
                    'rowIds' => $rowIds,
                ],
                [
                    'rowIds' => ArrayParameterType::BINARY,
                ],
            )
            ->willReturn(2);

        self::assertSame(2, (new ChangelogClaimService($connection))->claimBatch('product', $jobId, 100));
    }

    public function testClaimBatchClaimsNothingWhenNoRowIsFree(): void
    {
        $connection = $this->transactionalConnection();
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->expects($this->never())->method('executeStatement');

        self::assertSame(0, (new ChangelogClaimService($connection))->claimBatch('product', Uuid::randomHex(), 100));
    }

    /**
     * A row another run released while this job was working may now cover a newer change, so it
     * must survive the delete.
     */
    public function testDeleteClaimedRemovesOnlyRowsTheJobStillHolds(): void
    {
        $jobId = Uuid::randomHex();
        $rowIds = [Uuid::randomHex(), Uuid::randomHex()];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->callback(static function (string $sql): bool {
                    self::assertStringStartsWith('DELETE FROM', $sql);
                    self::assertStringContainsString('`id` IN (:rowIds)', $sql);
                    self::assertStringContainsString('`claimed_by_job_id` = :jobId', $sql);

                    return true;
                }),
                [
                    'rowIds' => Uuid::fromHexToBytesList($rowIds),
                    'jobId' => Uuid::fromHexToBytes($jobId),
                ],
                [
                    'rowIds' => ArrayParameterType::BINARY,
                ],
            )
            ->willReturn(1);

        self::assertSame(1, (new ChangelogClaimService($connection))->deleteClaimed($rowIds, $jobId));
    }

    public function testDeleteClaimedSkipsTheQueryWithoutRows(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        self::assertSame(0, (new ChangelogClaimService($connection))->deleteClaimed([], Uuid::randomHex()));
    }

    public function testReleaseReturnsOnlyTheJobsRows(): void
    {
        $jobId = Uuid::randomHex();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->callback(static function (string $sql): bool {
                    self::assertStringContainsString('SET `claimed_by_job_id` = NULL', $sql);
                    self::assertStringContainsString('`claimed_by_job_id` = :jobId', $sql);

                    return true;
                }),
                [
                    'jobId' => Uuid::fromHexToBytes($jobId),
                    'entityType' => 'product',
                ],
            )
            ->willReturn(1);

        self::assertSame(1, (new ChangelogClaimService($connection))->release('product', $jobId));
    }

    /**
     * Claims of a pending or running job are left alone, the current job's own claims are kept for
     * it to pick up again, and claims of finished, failed or deleted jobs are released. The stale
     * jobs are found without locking, then each is released by an exact match.
     */
    public function testReleaseFinishedJobClaimsReleasesEachStaleJobByExactMatch(): void
    {
        $currentJobId = Uuid::randomHex();
        $staleJobIds = [Uuid::randomHex(), Uuid::randomHex()];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchFirstColumn')
            ->with(
                $this->callback(static function (string $sql): bool {
                    self::assertStringStartsWith('SELECT DISTINCT', $sql);
                    self::assertStringNotContainsString('FOR UPDATE', $sql);
                    self::assertStringContainsString('`claimed_by_job_id` <> :currentJobId', $sql);
                    self::assertStringContainsString('NOT EXISTS (SELECT 1 FROM `nosto_scheduler_job` job', $sql);
                    self::assertStringContainsString('job.`status` IN (:activeStatuses)', $sql);

                    return true;
                }),
                [
                    'entityType' => 'product',
                    'currentJobId' => Uuid::fromHexToBytes($currentJobId),
                    'activeStatuses' => [JobEntity::TYPE_PENDING, JobEntity::TYPE_RUNNING],
                ],
                [
                    'activeStatuses' => ArrayParameterType::STRING,
                ],
            )
            ->willReturn(Uuid::fromHexToBytesList($staleJobIds));

        $released = [];
        $connection->expects($this->exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $params) use (&$released): int {
                self::assertStringContainsString('`claimed_by_job_id` = :jobId', $sql);
                $released[] = Uuid::fromBytesToHex($params['jobId']);

                return 3;
            });

        self::assertSame(
            6,
            (new ChangelogClaimService($connection))->releaseFinishedJobClaims('product', $currentJobId),
        );
        self::assertSame($staleJobIds, $released);
    }

    public function testReleaseFinishedJobClaimsReleasesNothingWithoutStaleJobs(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->expects($this->never())->method('executeStatement');

        self::assertSame(
            0,
            (new ChangelogClaimService($connection))->releaseFinishedJobClaims('product', Uuid::randomHex()),
        );
    }

    /**
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
     */
    private function transactionalConnection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('transactional')
            ->willReturnCallback(static fn (\Closure $claim): mixed => $claim($connection));

        return $connection;
    }
}
