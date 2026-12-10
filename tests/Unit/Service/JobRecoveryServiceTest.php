<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Service\JobRecoveryService;
use Nosto\NostoIntegration\Service\QueuedJobIdProvider;
use Nosto\Scheduler\Model\Job\JobFailureHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

final class JobRecoveryServiceTest extends TestCase
{
    private const JOB_TYPE_GROUPS = [
        [
            'nosto-integration-category-sync',
            'nosto-integration-exchange-rate-sync',
            'nosto-integration-order-sync',
            'nosto-integration-product-sync',
        ],
        ['nosto-integration-marketing-permission-sync'],
    ];

    public function testRecoverFailsChildJobsWhoseMessageIsNoLongerQueued(): void
    {
        $lostJobId = Uuid::randomHex();
        $queuedJobId = Uuid::randomHex();
        $failures = $this->recordFailures($jobFailureHandler);

        $service = $this->createService(
            $jobFailureHandler,
            children: [$lostJobId, $queuedJobId],
            queuedJobIds: [
                $queuedJobId => true,
            ],
        );

        self::assertSame(1, $service->recoverOrphanedJobs());
        self::assertSame([$lostJobId], array_column($failures(), 0));
        self::assertStringContainsString('queued message', $failures()[0][1]);
    }

    public function testRecoverDoesNotInspectTheQueueWhenThereAreNoOldChildJobs(): void
    {
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(true);
        $queuedJobIdProvider->expects($this->never())->method('getJobIds');

        $service = $this->createService(
            $this->createMock(JobFailureHandler::class),
            queuedJobIdProvider: $queuedJobIdProvider,
        );

        self::assertSame(0, $service->recoverOrphanedJobs());
    }

    public function testRecoverFailsParentsWhoseChildCreationStoppedWithoutLookingAtTheQueue(): void
    {
        $parentId = Uuid::randomHex();
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(true);
        $queuedJobIdProvider->expects($this->never())->method('getJobIds');
        $failures = $this->recordFailures($jobFailureHandler);

        $service = $this->createService(
            $jobFailureHandler,
            parents: [$parentId],
            queuedJobIdProvider: $queuedJobIdProvider,
        );

        self::assertSame(1, $service->recoverOrphanedJobs());
        self::assertSame([$parentId], array_column($failures(), 0));
        self::assertStringContainsString('child jobs', $failures()[0][1]);
    }

    public function testRecoverFailsUnfinishedChildJobsOfInactiveSyncsWhenTheQueueCannotBeInspected(): void
    {
        $firstChildId = Uuid::randomHex();
        $secondChildId = Uuid::randomHex();
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(false);
        $queuedJobIdProvider->method('getJobTypesByTransport')->willReturn([self::JOB_TYPE_GROUPS[0]]);
        $queuedJobIdProvider->expects($this->never())->method('getJobIds');
        $failures = $this->recordFailures($jobFailureHandler);

        $service = $this->createService(
            $jobFailureHandler,
            queuedJobIdProvider: $queuedJobIdProvider,
            inactiveParents: [Uuid::randomHex()],
            inactiveChildren: [$firstChildId, $secondChildId],
        );

        self::assertSame(2, $service->recoverOrphanedJobs());
        self::assertSame([$firstChildId, $secondChildId], array_column($failures(), 0));
        self::assertStringContainsString('no progress for 60 minutes', $failures()[0][1]);
        self::assertStringContainsString('newer queued jobs already started', $failures()[0][1]);
    }

    public function testInactivityCheckLooksUpTheUnfinishedChildJobsOfTheInactiveSyncsOnly(): void
    {
        $parentIds = [Uuid::randomHex(), Uuid::randomHex()];
        $childQuery = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params, array $types) use ($parentIds, &$childQuery): array {
                if (isset($params['parentIds'])) {
                    $childQuery ??= [$query, $params, $types];
                }

                return isset($params['lastActivityBefore']) ? $parentIds : [];
            },
        );

        $this->createNonDoctrineService($connection)->recoverOrphanedJobs();

        self::assertNotNull($childQuery);
        [$query, $params, $types] = $childQuery;
        self::assertSame(Uuid::fromHexToBytesList($parentIds), $params['parentIds']);
        self::assertSame(ArrayParameterType::BINARY, $types['parentIds']);
        self::assertSame(self::JOB_TYPE_GROUPS[0], $params['jobTypes']);
        self::assertSame(ArrayParameterType::STRING, $types['jobTypes']);
        self::assertSame('pending', $params['pendingStatus']);
        self::assertStringContainsString('LIMIT 500', $query);
    }

    public function testInactivityCheckOnlyFailsJobsThatANewerStartedJobOfTheSameQueueOvertook(): void
    {
        $childQuery = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$childQuery): array {
                if (isset($params['jobTypes'])) {
                    $childQuery ??= $query;
                }

                return isset($params['lastActivityBefore']) ? [Uuid::randomHex()] : [];
            },
        );

        $this->createNonDoctrineService($connection)->recoverOrphanedJobs();

        self::assertIsString($childQuery);
        self::assertStringContainsString('`status` = :pendingStatus', $childQuery);
        self::assertStringNotContainsString(':statuses', $childQuery);
        self::assertStringContainsString('COALESCE(`updated_at`, `created_at`) < (', $childQuery);
        self::assertStringContainsString('SELECT MAX(newer.`created_at`)', $childQuery);
        self::assertStringContainsString('newer.`type` IN (:jobTypes)', $childQuery);
        self::assertStringContainsString('newer.`started_at` <= :startedBefore', $childQuery);
    }

    public function testANewerJobMustHaveStartedTheTimeoutAndTenMoreMinutesAgo(): void
    {
        $params = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $queryParams) use (&$params): array {
                if (isset($queryParams['jobTypes'])) {
                    $params ??= $queryParams;
                }

                return isset($queryParams['lastActivityBefore']) ? [Uuid::randomHex()] : [];
            },
        );

        $this->createNonDoctrineService($connection, '90')->recoverOrphanedJobs();

        self::assertIsArray($params);
        self::assertIsString($params['startedBefore']);
        self::assertMinutesAgo(100, $params['startedBefore']);
    }

    public function testInactivityCheckLooksAtEachQueueOnItsOwn(): void
    {
        $jobTypeGroups = [
            ['nosto-integration-category-sync', 'nosto-integration-product-sync'],
            ['nosto-integration-order-sync'],
        ];
        $productJobId = Uuid::randomHex();
        $orderJobId = Uuid::randomHex();
        $jobTypesPerQuery = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$jobTypesPerQuery, $productJobId, $orderJobId): array {
                if (isset($params['lastActivityBefore'])) {
                    return [Uuid::randomHex()];
                }
                if (!isset($params['jobTypes'])) {
                    return [];
                }
                $jobTypesPerQuery[] = $params['jobTypes'];

                return $params['jobTypes'] === ['nosto-integration-order-sync'] ? [$orderJobId] : [$productJobId];
            },
        );
        $failures = $this->recordFailures($jobFailureHandler);

        $failedCount = $this->createNonDoctrineService(
            $connection,
            jobTypeGroups: $jobTypeGroups,
            jobFailureHandler: $jobFailureHandler,
        )->recoverOrphanedJobs();

        self::assertSame(2, $failedCount);
        self::assertSame($jobTypeGroups, $jobTypesPerQuery);
        self::assertSame([$productJobId, $orderJobId], array_column($failures(), 0));
    }

    public function testOnlyTheAbandonedCheckRunsWhenTheRoutingCannotBeRead(): void
    {
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$queries): array {
                $queries[] = $params;

                return [];
            },
        );

        $this->createNonDoctrineService($connection, jobTypeGroups: [])->recoverOrphanedJobs();

        self::assertCount(2, $queries);
        self::assertIsString($queries[0]['lastActivityBefore']);
        self::assertMinutesAgo(1440, $queries[0]['lastActivityBefore']);
        self::assertArrayHasKey('inactiveBefore', $queries[1]);
    }

    public function testAbandonedSyncsAreFailedAfterADayEvenWithoutANewerStartedJob(): void
    {
        $waitingJobId = Uuid::randomHex();
        $runningJobId = Uuid::randomHex();
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(false);
        $queuedJobIdProvider->method('getJobTypesByTransport')->willReturn(self::JOB_TYPE_GROUPS);
        $failures = $this->recordFailures($jobFailureHandler);

        $service = $this->createService(
            $jobFailureHandler,
            queuedJobIdProvider: $queuedJobIdProvider,
            inactiveParents: [Uuid::randomHex()],
            abandonedChildren: [$waitingJobId, $runningJobId],
        );

        self::assertSame(2, $service->recoverOrphanedJobs());
        self::assertSame([$waitingJobId, $runningJobId], array_column($failures(), 0));
        self::assertStringContainsString('no progress for 1440 minutes', $failures()[0][1]);
    }

    public function testRunningJobsAreOnlyFailedByTheAbandonedCheck(): void
    {
        $abandonedQuery = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$abandonedQuery): array {
                if (isset($params['parentIds']) && !isset($params['jobTypes'])) {
                    $abandonedQuery = $query;
                }

                return isset($params['lastActivityBefore']) ? [Uuid::randomHex()] : [];
            },
        );

        $this->createNonDoctrineService($connection)->recoverOrphanedJobs();

        self::assertIsString($abandonedQuery);
        self::assertStringContainsString('`status` IN (:statuses)', $abandonedQuery);
        self::assertStringContainsString('`type` LIKE :typePrefix', $abandonedQuery);
        self::assertStringContainsString('LIMIT 500', $abandonedQuery);
    }

    #[DataProvider('abandonedTimeoutProvider')]
    public function testTheAbandonedCheckWaitsADayOrTheTimeoutIfThatIsLonger(
        ?string $configuredTimeout,
        int $expectedInactiveMinutes,
        int $expectedAbandonedMinutes,
    ): void {
        $cutoffs = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$cutoffs): array {
                if (isset($params['lastActivityBefore'])) {
                    $cutoffs[] = $params['lastActivityBefore'];
                }

                return [];
            },
        );

        $this->createNonDoctrineService($connection, $configuredTimeout)->recoverOrphanedJobs();

        self::assertCount(2, $cutoffs);
        self::assertMinutesAgo($expectedInactiveMinutes, $cutoffs[0]);
        self::assertMinutesAgo($expectedAbandonedMinutes, $cutoffs[1]);
    }

    /**
     * @return iterable<string, array{string|null, int, int}>
     */
    public static function abandonedTimeoutProvider(): iterable
    {
        yield 'default timeout' => [null, 60, 1440];
        yield 'timeout longer than a day' => ['2000', 2000, 2000];
    }

    public function testInactivityCheckSkipsTheChildJobLookupWhenNoSyncIsInactive(): void
    {
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$queries): array {
                $queries[] = $params;

                return [];
            },
        );

        self::assertSame(0, $this->createNonDoctrineService($connection)->recoverOrphanedJobs());
        self::assertCount(3, $queries);
        self::assertArrayHasKey('lastActivityBefore', $queries[0]);
        self::assertArrayHasKey('lastActivityBefore', $queries[1]);
        self::assertArrayHasKey('inactiveBefore', $queries[2]);
    }

    public function testInactivityCheckCountsOnlyCreatedAndStartedJobsAsProgress(): void
    {
        $inactiveParentQuery = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$inactiveParentQuery): array {
                if (isset($params['lastActivityBefore'])) {
                    $inactiveParentQuery = $query;
                }

                return [];
            },
        );

        $this->createNonDoctrineService($connection)->recoverOrphanedJobs();

        self::assertIsString($inactiveParentQuery);
        self::assertStringContainsString('`started_at`', $inactiveParentQuery);
        self::assertStringNotContainsString('`updated_at`', $inactiveParentQuery);
        self::assertStringNotContainsString('`finished_at`', $inactiveParentQuery);
    }

    #[DataProvider('inactivityTimeoutProvider')]
    public function testInactivityTimeoutCanBeConfigured(int|string|null $configuredTimeout, int $expectedMinutes): void
    {
        $lastActivityBefore = null;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$lastActivityBefore): array {
                $lastActivityBefore ??= $params['lastActivityBefore'] ?? null;

                return [];
            },
        );

        $this->createNonDoctrineService($connection, $configuredTimeout)->recoverOrphanedJobs();

        self::assertIsString($lastActivityBefore);
        self::assertMinutesAgo($expectedMinutes, $lastActivityBefore);
    }

    /**
     * @return iterable<string, array{int|string|null, int}>
     */
    public static function inactivityTimeoutProvider(): iterable
    {
        yield 'not set' => [null, 60];
        yield 'empty' => ['', 60];
        yield 'env value' => ['90', 90];
        yield 'integer' => [120, 120];
        yield 'zero' => ['0', 60];
        yield 'negative' => ['-5', 60];
        yield 'not a number' => ['one hour', 60];
        yield 'one week' => ['10080', 10080];
        yield 'more than a week' => ['10081', 60];
    }

    #[DataProvider('invalidInactivityTimeoutProvider')]
    public function testAnInvalidInactivityTimeoutIsLogged(string $configuredTimeout): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('NOSTO_JOB_INACTIVITY_TIMEOUT_MINUTES must be a whole number from 60 to 10080'),
            );

        new JobRecoveryService(
            $this->createMock(Connection::class),
            $this->createMock(JobFailureHandler::class),
            $this->createMock(QueuedJobIdProvider::class),
            $logger,
            $configuredTimeout,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidInactivityTimeoutProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'not a number' => ['one hour'];
        yield 'below the minimum' => ['59'];
        yield 'more than a week' => ['10081'];
    }

    #[DataProvider('validOrMissingInactivityTimeoutProvider')]
    public function testAValidOrMissingInactivityTimeoutIsNotLogged(int|string|null $configuredTimeout): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        new JobRecoveryService(
            $this->createMock(Connection::class),
            $this->createMock(JobFailureHandler::class),
            $this->createMock(QueuedJobIdProvider::class),
            $logger,
            $configuredTimeout,
        );
    }

    /**
     * @return iterable<string, array{int|string|null}>
     */
    public static function validOrMissingInactivityTimeoutProvider(): iterable
    {
        yield 'not set' => [null];
        yield 'empty' => [''];
        yield 'env value' => ['90'];
        yield 'integer' => [120];
        yield 'minimum' => ['60'];
        yield 'maximum' => ['10080'];
    }

    public function testRecoverFailsStuckParentsWhenTheQueueCannotBeInspected(): void
    {
        $parentId = Uuid::randomHex();
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(false);
        $failures = $this->recordFailures($jobFailureHandler);

        $service = $this->createService(
            $jobFailureHandler,
            parents: [$parentId],
            queuedJobIdProvider: $queuedJobIdProvider,
        );

        self::assertSame(1, $service->recoverOrphanedJobs());
        self::assertSame([$parentId], array_column($failures(), 0));
        self::assertStringContainsString('child jobs', $failures()[0][1]);
    }

    public function testDoctrineTransportDoesNotUseTheInactivityCheck(): void
    {
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$queries): array {
                $queries[] = $params;

                return [];
            },
        );
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(true);

        (new JobRecoveryService(
            $connection,
            $this->createMock(JobFailureHandler::class),
            $queuedJobIdProvider,
            $this->createMock(LoggerInterface::class),
            1,
        ))->recoverOrphanedJobs();

        foreach ($queries as $params) {
            self::assertArrayNotHasKey('lastActivityBefore', $params);
            self::assertArrayNotHasKey('parentIds', $params);
        }
    }

    public function testRecoverFailsNothingWhenTheQueueCannotBeRead(): void
    {
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(true);
        $queuedJobIdProvider->method('getJobIds')->willThrowException(new RuntimeException('Unreadable message'));
        $jobFailureHandler = $this->createMock(JobFailureHandler::class);
        $jobFailureHandler->expects($this->never())->method('fail');

        $service = $this->createService(
            $jobFailureHandler,
            children: [Uuid::randomHex()],
            queuedJobIdProvider: $queuedJobIdProvider,
        );

        self::assertSame(0, $service->recoverOrphanedJobs());
    }

    public function testRecoverNeverThrowsWhenTheRecoveryItselfFails(): void
    {
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(true);
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willThrowException(new RuntimeException('Connection lost'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $service = new JobRecoveryService(
            $connection,
            $this->createMock(JobFailureHandler::class),
            $queuedJobIdProvider,
            $logger,
        );

        self::assertSame(0, $service->recoverOrphanedJobs());
    }

    public function testOnlyJobsThatWereActuallyFailedAreCounted(): void
    {
        $changedJobId = Uuid::randomHex();
        $skippedJobId = Uuid::randomHex();
        $jobFailureHandler = $this->createMock(JobFailureHandler::class);
        $jobFailureHandler->method('fail')->willReturnCallback(
            static fn (string $jobId): bool => $jobId === $changedJobId,
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('Marked 1 orphaned'));

        $service = $this->createService($jobFailureHandler, children: [$changedJobId, $skippedJobId], logger: $logger);

        self::assertSame(1, $service->recoverOrphanedJobs());
    }

    public function testRecoverFailsOnlyAFixedNumberOfJobsPerRun(): void
    {
        $children = array_map(static fn (): string => Uuid::randomHex(), range(1, 501));
        $jobFailureHandler = $this->createMock(JobFailureHandler::class);
        $jobFailureHandler->expects($this->exactly(500))->method('fail')->willReturn(true);

        $service = $this->createService($jobFailureHandler, children: $children);

        self::assertSame(500, $service->recoverOrphanedJobs());
    }

    public function testRecoveryOnlyLooksAtNostoJobs(): void
    {
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query, array $params) use (&$queries): array {
                $queries[] = $params;

                return [];
            },
        );
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(true);
        $service = new JobRecoveryService(
            $connection,
            $this->createMock(JobFailureHandler::class),
            $queuedJobIdProvider,
            $this->createMock(LoggerInterface::class),
        );

        $service->recoverOrphanedJobs();
        $service->failUnfinishedJobs('Plugin deactivated');

        self::assertCount(3, $queries);
        foreach ($queries as $params) {
            self::assertSame('nosto-integration%', $params['typePrefix']);
        }
    }

    public function testFailUnfinishedJobsKeepsGoingInBatchesUntilNothingIsLeft(): void
    {
        $firstBatch = array_map(static fn (): string => Uuid::randomHex(), range(1, 500));
        $secondBatch = [Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex()];
        $batches = [$firstBatch, $secondBatch];
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function (string $query) use (&$batches, &$queries): array {
                $queries[] = $query;

                return array_shift($batches) ?? [];
            },
        );
        $jobFailureHandler = $this->createMock(JobFailureHandler::class);
        $jobFailureHandler->expects($this->exactly(503))->method('fail')->willReturn(true);
        $service = new JobRecoveryService(
            $connection,
            $jobFailureHandler,
            $this->createMock(QueuedJobIdProvider::class),
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame(503, $service->failUnfinishedJobs('Plugin deactivated'));
        self::assertCount(2, $queries);
        self::assertStringContainsString('LIMIT 500', $queries[0]);
    }

    public function testFailUnfinishedJobsStopsWhenNothingCanBeFailedAnymore(): void
    {
        $batch = array_map(static fn (): string => Uuid::randomHex(), range(1, 500));
        $calls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static function () use (&$calls, $batch): array {
                ++$calls;

                return $batch;
            },
        );
        $jobFailureHandler = $this->createMock(JobFailureHandler::class);
        $jobFailureHandler->method('fail')->willReturn(false);
        $service = new JobRecoveryService(
            $connection,
            $jobFailureHandler,
            $this->createMock(QueuedJobIdProvider::class),
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame(0, $service->failUnfinishedJobs('Plugin deactivated'));
        self::assertSame(1, $calls);
    }

    public function testFailUnfinishedJobsPassesTheReasonOn(): void
    {
        $jobId = Uuid::randomHex();
        $failures = $this->recordFailures($jobFailureHandler);
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnOnConsecutiveCalls([$jobId], []);
        $service = new JobRecoveryService(
            $connection,
            $jobFailureHandler,
            $this->createMock(QueuedJobIdProvider::class),
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame(1, $service->failUnfinishedJobs('Plugin deactivated'));
        self::assertSame([[$jobId, 'Plugin deactivated']], $failures());
    }

    public function testFailUnfinishedJobsNeverThrowsWhenTheCleanupFails(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willThrowException(new RuntimeException('Connection lost'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $service = new JobRecoveryService(
            $connection,
            $this->createMock(JobFailureHandler::class),
            $this->createMock(QueuedJobIdProvider::class),
            $logger,
        );

        self::assertSame(0, $service->failUnfinishedJobs('Plugin deactivated'));
    }

    /**
     * @param list<list<string>> $jobTypeGroups
     */
    private function createNonDoctrineService(
        Connection $connection,
        int|string|null $inactivityTimeoutMinutes = null,
        array $jobTypeGroups = self::JOB_TYPE_GROUPS,
        ?JobFailureHandler $jobFailureHandler = null,
    ): JobRecoveryService {
        $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
        $queuedJobIdProvider->method('isAvailable')->willReturn(false);
        $queuedJobIdProvider->method('getJobTypesByTransport')->willReturn($jobTypeGroups);

        return new JobRecoveryService(
            $connection,
            $jobFailureHandler ?? $this->createMock(JobFailureHandler::class),
            $queuedJobIdProvider,
            $this->createMock(LoggerInterface::class),
            $inactivityTimeoutMinutes,
        );
    }

    /**
     * @param list<string> $children
     * @param list<string> $parents
     * @param array<string, true> $queuedJobIds
     * @param list<string> $inactiveParents
     * @param list<string> $inactiveChildren
     * @param list<string> $abandonedChildren
     */
    private function createService(
        JobFailureHandler $jobFailureHandler,
        array $children = [],
        array $parents = [],
        array $queuedJobIds = [],
        ?QueuedJobIdProvider $queuedJobIdProvider = null,
        ?LoggerInterface $logger = null,
        array $inactiveParents = [],
        array $inactiveChildren = [],
        array $abandonedChildren = [],
    ): JobRecoveryService {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(
            static fn (string $query, array $params): array => match (true) {
                isset($params['createdBefore']) => $children,
                isset($params['inactiveBefore']) => $parents,
                isset($params['lastActivityBefore']) => $inactiveParents,
                isset($params['jobTypes']) => $inactiveChildren,
                isset($params['parentIds']) => $abandonedChildren,
                default => [],
            },
        );
        if ($queuedJobIdProvider === null) {
            $queuedJobIdProvider = $this->createMock(QueuedJobIdProvider::class);
            $queuedJobIdProvider->method('isAvailable')->willReturn(true);
            $queuedJobIdProvider->method('getJobIds')->willReturn($queuedJobIds);
        }

        return new JobRecoveryService(
            $connection,
            $jobFailureHandler,
            $queuedJobIdProvider,
            $logger ?? $this->createMock(LoggerInterface::class),
        );
    }

    private static function assertMinutesAgo(int $expectedMinutes, string $storageDateTime): void
    {
        $expected = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify(
            sprintf('-%d minutes', $expectedMinutes),
        );
        $actual = DateTimeImmutable::createFromFormat(
            Defaults::STORAGE_DATE_TIME_FORMAT,
            $storageDateTime,
            new DateTimeZone('UTC'),
        );
        self::assertInstanceOf(DateTimeImmutable::class, $actual);
        self::assertLessThan(60, abs($expected->getTimestamp() - $actual->getTimestamp()));
    }

    /**
     * @return callable(): list<array{string, string}>
     */
    private function recordFailures(?JobFailureHandler &$jobFailureHandler): callable
    {
        $failures = [];
        $jobFailureHandler = $this->createMock(JobFailureHandler::class);
        $jobFailureHandler->method('fail')->willReturnCallback(
            static function (string $jobId, string $reason) use (&$failures): bool {
                $failures[] = [$jobId, $reason];

                return true;
            },
        );

        return static function () use (&$failures): array {
            return $failures;
        };
    }
}
