<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Model\Operation;

use Nosto\NostoIntegration\Async\CategorySyncMessage;
use Nosto\NostoIntegration\Async\EntityChangelogSyncMessage;
use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Entity\Changelog\ChangelogCollection;
use Nosto\NostoIntegration\Entity\Changelog\ChangelogEntity;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Model\Nosto\Account\Provider as AccountProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Model\Operation\EntityChangelogSyncHandler;
use Nosto\NostoIntegration\Service\ChangelogClaimService;
use Nosto\Scheduler\Model\Job\JobHelper;
use Nosto\Scheduler\Model\Job\JobResult;
use Nosto\Scheduler\Model\JobScheduler;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AutoIncrementField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\{EntitySearchResult, IdSearchResult};
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\{EqualsAnyFilter, EqualsFilter};
use Shopware\Core\Framework\Uuid\Uuid;

final class EntityChangelogSyncHandlerTest extends TestCase
{
    public function testExecuteSchedulesProductAndCategoryJobsAndDeletesProcessedRows(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);

        $productId = Uuid::randomHex();
        $categoryId = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            $this->batches([
                // Three rows for one product: they collapse into a single payload entry, and the
                // newest product number wins.
                'product' => [[
                    self::event($productId, 'product', 'SW-DEMO-OLD'),
                    self::event($productId, 'product', 'SW-DEMO-MID'),
                    self::event($productId, 'product', 'SW-DEMO-1'),
                ]],
                'category' => [[self::event($categoryId, 'category', null)]],
            ]),
        );

        $deletedRows = [];
        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            changelogClaimService: $this->deletingClaimService($deletedRows),
        );

        $result = $handler->execute($message);

        self::assertInstanceOf(JobResult::class, $result);
        self::assertCount(2, $scheduled);
        self::assertInstanceOf(ProductSyncMessage::class, $scheduled[0]);
        self::assertInstanceOf(CategorySyncMessage::class, $scheduled[1]);
        self::assertSame([
            $productId => 'SW-DEMO-1',
        ], $scheduled[0]->getProductIds());
        // Only the changelog requests a moved variant itself, so only its syncs delete variants of excluded parents.
        self::assertTrue($scheduled[0]->isDeleteVariantsOfExcludedParents());
        self::assertSame([$categoryId], array_values($scheduled[1]->getCategoryIds()));

        // Exactly the rows that were read are removed, by row id, never by entity id, and only while
        // this job still holds them.
        self::assertCount(3, $deletedRows[0]['rowIds']);
        self::assertSame($message->getJobId(), $deletedRows[0]['jobId']);
        self::assertCount(1, $deletedRows[1]['rowIds']);
        self::assertSame(2, $jobHelperRecorder->marks[1][1]);
    }

    public function testExecuteSchedulesDynamicCategoryProductsAsDirectChangelogChildren(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $firstProductStreamId = Uuid::randomHex();
        $secondProductStreamId = Uuid::randomHex();
        $firstProductId = Uuid::randomHex();
        $secondProductId = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            $this->batches([
                EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME => [[
                    self::event(
                        $firstProductStreamId,
                        EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                        null,
                    ),
                    self::event(
                        $secondProductStreamId,
                        EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                        null,
                    ),
                ]],
            ]),
        );

        $productRepository = $this->createMock(EntityRepository::class);
        $productRepository->method('getDefinition')->willReturn($this->createDefinition('product_test'));
        $productSearchCall = 0;
        $productRepository->method('searchIds')->willReturnCallback(
            static function (Criteria $criteria, Context $callContext) use (
                &$productSearchCall,
                $context,
                $firstProductId,
                $firstProductStreamId,
                $secondProductId,
                $secondProductStreamId,
            ): IdSearchResult {
                self::assertSame($context->getVersionId(), $callContext->getVersionId());
                $streamFilter = null;
                foreach ($criteria->getFilters() as $filter) {
                    if ($filter instanceof EqualsAnyFilter && $filter->getField() === 'streams.id') {
                        $streamFilter = $filter;
                    }
                }
                self::assertNotNull($streamFilter);
                self::assertSame([$firstProductStreamId, $secondProductStreamId], $streamFilter->getValue());

                ++$productSearchCall;
                $rows = match ($productSearchCall) {
                    1 => [
                        $firstProductId => [
                            'primaryKey' => $firstProductId,
                            'data' => [
                                'autoIncrement' => 1,
                            ],
                        ],
                    ],
                    2 => [
                        $secondProductId => [
                            'primaryKey' => $secondProductId,
                            'data' => [
                                'autoIncrement' => 2,
                            ],
                        ],
                    ],
                    default => [],
                };

                return new IdSearchResult(count($rows), $rows, $criteria, $callContext);
            },
        );

        $productHelper = $this->createMock(ProductHelper::class);
        $productHelper->expects(self::exactly(2))
            ->method('loadParentOrderNumberMapping')
            ->willReturnCallback(static fn (array $productIds): array => [
                $productIds[0] => $productIds[0] === $firstProductId ? 'SW-1' : 'SW-2',
            ]);

        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            productRepository: $productRepository,
            productHelper: $productHelper,
        );

        $result = $handler->execute($message);

        self::assertCount(2, $scheduled);
        self::assertInstanceOf(ProductSyncMessage::class, $scheduled[0]);
        self::assertInstanceOf(ProductSyncMessage::class, $scheduled[1]);
        self::assertSame($message->getJobId(), $scheduled[0]->getParentJobId());
        self::assertSame($message->getJobId(), $scheduled[1]->getParentJobId());
        self::assertSame([
            $firstProductId => 'SW-1',
        ], $scheduled[0]->getProductIds());
        self::assertSame([
            $secondProductId => 'SW-2',
        ], $scheduled[1]->getProductIds());
        self::assertSame(
            'Job with payload of 2 updated products from 2 dynamic product groups has been scheduled for 1 accounts.',
            $result->getMessages()[0]->getMessage(),
        );
        self::assertSame(2, $jobHelperRecorder->marks[1][1]);
    }

    /**
     * A stream claimed again in a later batch of the same run has a row written after its earlier sync
     * was dispatched, which may have loaded older data, so it is synced again. Each sync sends a
     * parent once, even when several of its variants are in the group.
     */
    public function testExecuteSyncsAStreamAgainWhenALaterBatchHasItAgain(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $productStreamId = Uuid::randomHex();
        $parentId = Uuid::randomHex();
        $variantIds = [Uuid::randomHex(), Uuid::randomHex()];

        $repository = $this->createMock(EntityRepository::class);
        $streamRow = static fn (): ChangelogEntity => self::event(
            $productStreamId,
            EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
            null,
        );
        $repository->method('search')->willReturnCallback($this->batches([
            EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME => [[$streamRow()], [$streamRow()]],
        ]));

        // Each stream lookup returns one page per variant, then nothing.
        $productRepository = $this->createMock(EntityRepository::class);
        $productRepository->method('getDefinition')->willReturn($this->createDefinition('product_test'));
        $productSearchCall = 0;
        $productRepository->method('searchIds')->willReturnCallback(
            static function (Criteria $criteria, Context $callContext) use (
                &$productSearchCall,
                $variantIds
            ): IdSearchResult {
                $variantId = $variantIds[$productSearchCall++ % 3] ?? null;
                $rows = $variantId === null ? [] : [
                    $variantId => [
                        'primaryKey' => $variantId,
                        'data' => [
                            'autoIncrement' => $productSearchCall,
                        ],
                    ],
                ];

                return new IdSearchResult(count($rows), $rows, $criteria, $callContext);
            },
        );

        $productHelper = $this->createMock(ProductHelper::class);
        $productHelper->method('loadParentOrderNumberMapping')->willReturn([
            $parentId => 'SW-PARENT',
        ]);

        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            productRepository: $productRepository,
            productHelper: $productHelper,
        );

        $handler->execute($message);

        self::assertSame(
            [[
                $parentId => 'SW-PARENT',
            ], [
                $parentId => 'SW-PARENT',
            ]],
            array_map(static fn (ProductSyncMessage $job): array => $job->getProductIds(), $scheduled),
        );
        // A product group's members are parents, so nothing of theirs needs the variant delete.
        self::assertSame(
            [false, false],
            array_map(
                static fn (ProductSyncMessage $job): bool => $job->isDeleteVariantsOfExcludedParents(),
                $scheduled,
            ),
        );
    }

    public function testExecuteDoesNotQueryDynamicCategoryProductsWithoutAccounts(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $productStreamId = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            $this->batches([
                EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME => [[
                    self::event(
                        $productStreamId,
                        EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                        null,
                    ),
                ]],
            ]),
        );

        $productRepository = $this->createMock(EntityRepository::class);
        $productRepository->expects(self::never())->method('getDefinition');
        $productRepository->expects(self::never())->method('searchIds');

        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            productRepository: $productRepository,
            accounts: [],
        );

        $result = $handler->execute($message);

        self::assertSame([], $scheduled);
        self::assertSame(
            'Job with payload of 0 updated products from 1 dynamic product groups has been scheduled for 0 accounts.',
            $result->getMessages()[0]->getMessage(),
        );
        self::assertSame(0, $jobHelperRecorder->marks[1][1]);
    }

    /**
     * Guards the bug this handler was changed for: the previous implementation advanced an OFFSET
     * past rows it had just deleted, so every second batch was skipped. Three batches in, three
     * batches scheduled, every row removed.
     */
    public function testExecuteSchedulesEveryBatchWhenMoreRowsArePendingThanOneBatchHolds(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);

        $first = [Uuid::randomHex(), Uuid::randomHex()];
        $second = [Uuid::randomHex(), Uuid::randomHex()];
        $third = [Uuid::randomHex()];

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            $this->batches([
                'product' => [
                    array_map(static fn (string $id) => self::event($id, 'product', 'SW-' . $id), $first),
                    array_map(static fn (string $id) => self::event($id, 'product', 'SW-' . $id), $second),
                    array_map(static fn (string $id) => self::event($id, 'product', 'SW-' . $id), $third),
                ],
            ]),
        );

        $deletedRows = [];
        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            changelogClaimService: $this->deletingClaimService($deletedRows),
        );

        $handler->execute($message);

        // One product job per batch, none skipped.
        self::assertCount(3, $scheduled);
        $scheduledIds = array_merge(
            array_keys($scheduled[0]->getProductIds()),
            array_keys($scheduled[1]->getProductIds()),
            array_keys($scheduled[2]->getProductIds()),
        );
        self::assertSame(
            array_merge($first, $second, $third),
            $scheduledIds,
            'every pending entity must be scheduled exactly once, in order',
        );

        // And every batch's rows are removed, so nothing is left behind for a later run.
        self::assertCount(3, $deletedRows);
        self::assertSame(
            [
                2, 2, 1],
            array_map(static fn (array $delete): int => count($delete['rowIds']), $deletedRows),
        );
    }

    public function testExecuteStopsWhenABatchSurvivesItsDeletion(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $productId = Uuid::randomHex();
        $rowId = Uuid::randomHex();

        // The same row, with the same row id, comes back every time: the delete removes nothing.
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($productId, $rowId): EntitySearchResult {
                if (self::extractEntityType($criteria) !== 'product') {
                    return self::searchResult([], $criteria, $context);
                }

                return self::searchResult([self::event($productId, 'product', 'SW-1', $rowId)], $criteria, $context);
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $logger->expects(self::never())->method('warning');

        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            $logger,
        );

        $result = $handler->execute($message);

        // Handled once, then the guard aborts instead of looping forever.
        self::assertInstanceOf(JobResult::class, $result);
        self::assertCount(1, $scheduled);
        self::assertInstanceOf(ProductSyncMessage::class, $scheduled[0]);
    }

    /**
     * The realistic shape of a stuck row: writes keep arriving, so every batch looks different,
     * and only one row is repeated. Comparing whole batches would never spot it.
     */
    public function testExecuteStopsWhenOneRowSurvivesItsDeletionWhileOtherRowsChange(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $stuckRowId = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($stuckRowId): EntitySearchResult {
                if (self::extractEntityType($criteria) !== 'product') {
                    return self::searchResult([], $criteria, $context);
                }

                return self::searchResult([
                    self::event(Uuid::randomHex(), 'product', 'SW-STUCK', $stuckRowId),
                    // A different row every time, as new writes land.
                    self::event(Uuid::randomHex(), 'product', 'SW-FRESH'),
                ], $criteria, $context);
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $logger->expects(self::never())->method('warning');

        $scheduled = [];
        $handler = $this->handler($repository, $this->recordingScheduler($scheduled), $jobHelperRecorder, $logger);

        $handler->execute($message);

        // The first batch is handled, the second shows the repeat and aborts.
        self::assertCount(1, $scheduled);
    }

    /**
     * A run cannot be held open forever by rows arriving faster than they are handled: it stops at
     * the batch limit and leaves the rest to the next scheduled run.
     */
    public function testExecuteStopsAtTheBatchLimitWhenRowsKeepArriving(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);

        // Never empties, and never repeats a row id, so only the limit can end the loop.
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context): EntitySearchResult {
                if (self::extractEntityType($criteria) !== 'product') {
                    return self::searchResult([], $criteria, $context);
                }

                return self::searchResult([self::event(Uuid::randomHex(), 'product', 'SW-1')], $criteria, $context);
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $logger->expects(self::never())->method('error');

        $scheduled = [];
        $handler = $this->handler($repository, $this->recordingScheduler($scheduled), $jobHelperRecorder, $logger);

        $result = $handler->execute($message);

        self::assertInstanceOf(JobResult::class, $result);
        self::assertCount(1000, $scheduled, 'the run is bounded, and everything handled is still scheduled');
    }

    /**
     * A sync can load data as soon as it is dispatched, so its rows must be claimed first. A change
     * written after the claim then queues a row of its own instead of relying on a row being deleted.
     */
    public function testExecuteClaimsRowsBeforeSchedulingAndReadsOnlyTheJobsClaims(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $productId = Uuid::randomHex();

        $calls = [];
        $claimedFilters = [];
        $repository = $this->createMock(EntityRepository::class);
        $batches = $this->batches([
            'product' => [[self::event($productId, 'product', 'SW-1')]],
        ]);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use (
                $batches,
                &$calls,
                &$claimedFilters,
            ): EntitySearchResult {
                if (self::extractEntityType($criteria) === 'product') {
                    $calls[] = 'fetch';
                    $claimedFilters[] = self::extractClaimedByJobId($criteria);
                }

                return $batches($criteria, $context);
            },
        );

        $claimService = $this->recordingClaimService($calls, 'product');

        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('schedule')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'schedule';
        });

        $handler = $this->handler(
            $repository,
            $jobScheduler,
            $jobHelperRecorder,
            changelogClaimService: $claimService,
        );
        $handler->execute($message);

        self::assertSame([
            'releaseFinishedJobClaims',
            'fetch',
            'claimBatch',
            'fetch',
            'schedule',
            'deleteClaimed',
            'claimBatch',
            'fetch',
        ], $calls);
        self::assertSame(array_fill(0, 3, $message->getJobId()), $claimedFilters);
    }

    public function testExecuteReleasesClaimedRowsWhenSchedulingFails(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            $this->batches([
                'product' => [[self::event(Uuid::randomHex(), 'product', 'SW-1')]],
            ]),
        );
        $calls = [];
        $claimService = $this->recordingClaimService($calls, 'product');

        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('schedule')->willThrowException(new \RuntimeException('broker unavailable'));

        $handler = $this->handler(
            $repository,
            $jobScheduler,
            $jobHelperRecorder,
            changelogClaimService: $claimService,
        );

        try {
            $handler->execute($message);
            self::fail('The scheduling error must reach the job runner.');
        } catch (\RuntimeException $e) {
            self::assertSame('broker unavailable', $e->getMessage());
        }

        // The rows are released, not deleted.
        self::assertSame(['releaseFinishedJobClaims', 'claimBatch', 'release'], $calls);
    }

    public function testExecuteReleasesClaimedRowsWhenTheBatchLimitIsReached(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context): EntitySearchResult {
                if (self::extractEntityType($criteria) !== 'product') {
                    return self::searchResult([], $criteria, $context);
                }

                return self::searchResult([self::event(Uuid::randomHex(), 'product', 'SW-1')], $criteria, $context);
            },
        );

        $calls = [];
        $claimService = $this->recordingClaimService($calls, 'product');

        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            changelogClaimService: $claimService,
        );
        $handler->execute($message);

        self::assertSame('release', $calls[array_key_last($calls)]);
        self::assertSame(1, count(array_keys($calls, 'release', true)));
    }

    public function testExecuteReleasesClaimedRowsWhenARowSurvivesItsDeletion(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $productId = Uuid::randomHex();
        $rowId = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($productId, $rowId): EntitySearchResult {
                if (self::extractEntityType($criteria) !== 'product') {
                    return self::searchResult([], $criteria, $context);
                }

                return self::searchResult([self::event($productId, 'product', 'SW-1', $rowId)], $criteria, $context);
            },
        );

        $calls = [];
        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            changelogClaimService: $this->recordingClaimService($calls, 'product'),
        );
        $handler->execute($message);

        // The stuck row is handed back for a later run instead of staying claimed.
        self::assertSame('release', $calls[array_key_last($calls)]);
    }

    /**
     * A message redelivered after a worker died runs again under the same job id. The rows it claimed
     * before are handled first, and new rows are claimed only once none are held, so a job that keeps
     * crashing never holds more than one batch.
     */
    public function testExecuteHandlesRowsTheJobAlreadyHoldsBeforeClaimingMore(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $heldRows = [
            self::event(Uuid::randomHex(), 'product', 'SW-1'),
            self::event(Uuid::randomHex(), 'product', 'SW-2'),
        ];
        $newRow = self::event(Uuid::randomHex(), 'product', 'SW-3');

        $calls = [];
        $repository = $this->createMock(EntityRepository::class);
        $batches = $this->batches([
            'product' => [[$newRow]],
        ], [
            'product' => [[$heldRows[0]], [$heldRows[1]]],
        ]);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($batches, &$calls): EntitySearchResult {
                $result = $batches($criteria, $context);
                if (self::extractEntityType($criteria) === 'product') {
                    $calls[] = 'fetch:' . implode(',', array_map(
                        static fn (ChangelogEntity $event): string => (string) $event->getProductNumber(),
                        array_values($result->getEntities()->getElements()),
                    ));
                }

                return $result;
            },
        );

        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            changelogClaimService: $this->recordingClaimService($calls, 'product'),
        );
        $handler->execute($message);

        self::assertSame([
            'releaseFinishedJobClaims',
            'fetch:SW-1',
            'deleteClaimed',
            'fetch:SW-2',
            'deleteClaimed',
            'fetch:',
            'claimBatch',
            'fetch:SW-3',
            'deleteClaimed',
            'claimBatch',
            'fetch:',
        ], $calls);
        self::assertCount(3, $scheduled);
    }

    /**
     * RabbitMQ accepts the sync for account A, then queueing the sync for account B fails. The batch
     * is released rather than deleted, so a later run claims it again and queues both accounts.
     */
    public function testExecuteKeepsTheBatchRecoverableWhenQueueingFailsForOneAccount(): void
    {
        $context = Context::createDefaultContext();
        $productId = Uuid::randomHex();
        $row = self::event($productId, 'product', 'SW-1');
        $accounts = [];
        foreach (['channel-a', 'channel-b'] as $channelId) {
            $account = $this->createMock(Account::class);
            $account->method('getChannelId')->willReturn($channelId);
            $account->method('getLanguageId')->willReturn('language-id');
            $accounts[] = $account;
        }

        // Both runs share one changelog, so the second run only sees the row if the first released it.
        $changelog = new \ArrayObject([
            $row->getId() => [
                'row' => $row,
                'claimedBy' => null,
            ],
        ]);
        [$repository, $claimService] = $this->inMemoryChangelog($changelog);

        // First run: account A's job is queued, account B's job fails.
        $failingScheduler = $this->createMock(JobScheduler::class);
        $failingScheduler->expects(self::exactly(2))->method('schedule')->willReturnOnConsecutiveCalls(
            null,
            self::throwException(new \RuntimeException('Queue unavailable')),
        );
        $handler = $this->handler(
            $repository,
            $failingScheduler,
            $jobHelperRecorder,
            accounts: $accounts,
            changelogClaimService: $claimService,
        );

        try {
            $handler->execute(new EntityChangelogSyncMessage(Uuid::randomHex(), $context));
            self::fail('The queueing error must reach the job runner.');
        } catch (\RuntimeException) {
        }

        // The batch was neither deleted nor left claimed by the failed job.
        self::assertSame([
            $row->getId() => null,
        ], array_map(static fn (array $entry): ?string => $entry['claimedBy'], $changelog->getArrayCopy()));

        // Later run: the released row is claimed again, and both accounts are queued.
        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            accounts: $accounts,
            changelogClaimService: $claimService,
        );
        $handler->execute(new EntityChangelogSyncMessage(Uuid::randomHex(), $context));

        self::assertSame(['channel-a', 'channel-b'], array_map(
            static fn (ProductSyncMessage $job): ?string => $job->getChannelId(),
            $scheduled,
        ));
        self::assertSame([
            $productId => 'SW-1',
        ], $scheduled[1]->getProductIds());
        self::assertCount(0, $changelog, 'the row is deleted once both accounts are queued');
    }

    /**
     * When another run releases this job's rows mid-run, they are kept for a later claim. If this job
     * claims them again straight away, the safety net stops this entity type and releases the claims,
     * so the next run handles them. Nothing is lost, and nothing is wrong, so it is not an error.
     */
    public function testExecuteStopsAndReleasesWhenItClaimsRowsAnotherRunReleased(): void
    {
        $context = Context::createDefaultContext();
        $message = new EntityChangelogSyncMessage(Uuid::randomHex(), $context);
        $row = self::event(Uuid::randomHex(), 'product', 'SW-1');

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            $this->batches([
                'product' => [[$row], [$row]],
            ]),
        );

        $claimService = $this->createMock(ChangelogClaimService::class);
        // Released by another run before this job deleted it, so nothing is deleted.
        $claimService->method('deleteClaimed')->willReturn(0);
        $claimService->expects(self::once())->method('release')->with('product', $message->getJobId());

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'Nosto: changelog rows were released by another run, leaving them for the next run.',
                self::callback(static function (array $logContext): bool {
                    self::assertSame(1, $logContext['previous_batch_size']);
                    self::assertSame(0, $logContext['previous_batch_deleted']);

                    return true;
                }),
            );

        $scheduled = [];
        $handler = $this->handler(
            $repository,
            $this->recordingScheduler($scheduled),
            $jobHelperRecorder,
            $logger,
            changelogClaimService: $claimService,
        );
        $handler->execute($message);

        self::assertCount(1, $scheduled);
    }

    /**
     * Serves, per entity type, the rows the job already holds, then one empty read (nothing held
     * any more), then the given batches as they are claimed, then nothing.
     *
     * @param array<string, list<list<ChangelogEntity>>> $batchesByType
     * @param array<string, list<list<ChangelogEntity>>> $heldByType
     */
    private function batches(array $batchesByType, array $heldByType = []): callable
    {
        $calls = [];

        return static function (Criteria $criteria, Context $context) use (
            $batchesByType,
            $heldByType,
            &$calls
        ): EntitySearchResult {
            $entityType = self::extractEntityType($criteria) ?? '';
            $index = $calls[$entityType] ?? 0;
            $calls[$entityType] = $index + 1;
            $reads = [...($heldByType[$entityType] ?? []), [], ...($batchesByType[$entityType] ?? [])];

            return self::searchResult($reads[$index] ?? [], $criteria, $context);
        };
    }

    /**
     * @param list<array{rowIds: list<string>, jobId: string}> $deletedRows
     */
    private function deletingClaimService(array &$deletedRows): ChangelogClaimService
    {
        $claimService = $this->createMock(ChangelogClaimService::class);
        $claimService->method('deleteClaimed')->willReturnCallback(
            static function (array $rowIds, string $jobId) use (&$deletedRows): int {
                $deletedRows[] = [
                    'rowIds' => $rowIds,
                    'jobId' => $jobId,
                ];

                return count($rowIds);
            },
        );

        return $claimService;
    }

    /**
     * @param list<object> $scheduled
     */
    private function recordingScheduler(array &$scheduled): JobScheduler
    {
        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('schedule')->willReturnCallback(
            static function (object $job) use (&$scheduled): void {
                $scheduled[] = $job;
            },
        );

        return $jobScheduler;
    }

    private function handler(
        EntityRepository $repository,
        JobScheduler $jobScheduler,
        ?EntityChangelogJobHelperRecorder &$recorder = null,
        ?LoggerInterface $logger = null,
        ?EntityRepository $productRepository = null,
        ?ProductHelper $productHelper = null,
        ?array $accounts = null,
        ?ChangelogClaimService $changelogClaimService = null,
    ): EntityChangelogSyncHandler {
        $recorder = new EntityChangelogJobHelperRecorder();
        // By default every claimed row is deleted, as it is when no other run interferes.
        $deletedRows = [];

        if ($accounts === null) {
            $account = $this->createMock(Account::class);
            $account->method('getChannelId')->willReturn('channel-id');
            $account->method('getLanguageId')->willReturn('language-id');
            $accounts = [$account];
        }

        $accountProvider = $this->createMock(AccountProvider::class);
        $accountProvider->method('all')->willReturn($accounts);

        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isEnabledMultiCurrency')->willReturn(false);
        $configProvider->method('isEnabledProductSyncExtraLogging')->willReturn(false);

        return new EntityChangelogSyncHandler(
            $repository,
            $productRepository ?? $this->createMock(EntityRepository::class),
            $jobScheduler,
            new EntityChangelogRecordingJobHelper($recorder),
            $configProvider,
            $accountProvider,
            $productHelper ?? $this->createMock(ProductHelper::class),
            $logger ?? $this->createMock(LoggerInterface::class),
            $changelogClaimService ?? $this->deletingClaimService($deletedRows),
        );
    }

    /**
     * Records the claim calls made for one entity type, in order, into $calls.
     *
     * @param list<string> $calls
     */
    private function recordingClaimService(array &$calls, string $entityType): ChangelogClaimService
    {
        $claimService = $this->createMock(ChangelogClaimService::class);
        foreach (['releaseFinishedJobClaims', 'claimBatch', 'release'] as $method) {
            $claimService->method($method)->willReturnCallback(
                static function (string $callEntityType) use (&$calls, $entityType, $method): int {
                    if ($callEntityType === $entityType) {
                        $calls[] = $method;
                    }

                    return 0;
                },
            );
        }
        $claimService->method('deleteClaimed')->willReturnCallback(
            static function (array $rowIds) use (&$calls): int {
                $calls[] = 'deleteClaimed';

                return count($rowIds);
            },
        );

        return $claimService;
    }

    /**
     * A changelog table kept in memory: rows can be claimed, released and deleted, and searches
     * return the rows a job holds, as the real claim service and repository do.
     *
     * @param \ArrayObject<string, array{row: ChangelogEntity, claimedBy: string|null}> $changelog
     *
     * @return array{EntityRepository, ChangelogClaimService}
     */
    private function inMemoryChangelog(\ArrayObject $changelog): array
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use ($changelog): EntitySearchResult {
                $jobId = self::extractClaimedByJobId($criteria);
                $rows = [];
                foreach ($changelog as $entry) {
                    if ($entry['row']->getEntityType() === self::extractEntityType(
                        $criteria,
                    ) && $entry['claimedBy'] === $jobId) {
                        $rows[] = $entry['row'];
                    }
                }

                return self::searchResult($rows, $criteria, $context);
            },
        );

        $claimService = $this->createMock(ChangelogClaimService::class);
        $claimService->method('claimBatch')->willReturnCallback(
            static function (string $entityType, string $jobId) use ($changelog): int {
                $claimed = 0;
                foreach ($changelog as $id => $entry) {
                    if ($entry['row']->getEntityType() === $entityType && $entry['claimedBy'] === null) {
                        $changelog[$id] = [
                            ...$entry,
                            'claimedBy' => $jobId,
                        ];
                        ++$claimed;
                    }
                }

                return $claimed;
            },
        );
        $claimService->method('release')->willReturnCallback(
            static function (string $entityType, string $jobId) use ($changelog): int {
                $released = 0;
                foreach ($changelog as $id => $entry) {
                    if ($entry['row']->getEntityType() === $entityType && $entry['claimedBy'] === $jobId) {
                        $changelog[$id] = [
                            ...$entry,
                            'claimedBy' => null,
                        ];
                        ++$released;
                    }
                }

                return $released;
            },
        );
        $claimService->method('deleteClaimed')->willReturnCallback(
            static function (array $rowIds, string $jobId) use ($changelog): int {
                $deleted = 0;
                foreach ($rowIds as $rowId) {
                    if (($changelog[$rowId]['claimedBy'] ?? null) === $jobId) {
                        unset($changelog[$rowId]);
                        ++$deleted;
                    }
                }

                return $deleted;
            },
        );

        return [$repository, $claimService];
    }

    private static function extractClaimedByJobId(Criteria $criteria): ?string
    {
        foreach ($criteria->getFilters() as $filter) {
            if ($filter instanceof EqualsFilter && $filter->getField() === 'claimedByJobId') {
                return (string) $filter->getValue();
            }
        }

        return null;
    }

    private static function extractEntityType(Criteria $criteria): ?string
    {
        foreach ($criteria->getFilters() as $filter) {
            if ($filter instanceof EqualsFilter && $filter->getField() === 'entityType') {
                return (string) $filter->getValue();
            }
        }

        return null;
    }

    private static function event(
        string $entityId,
        string $entityType,
        ?string $productNumber,
        ?string $rowId = null,
    ): ChangelogEntity {
        $event = new ChangelogEntity();
        $event->setId($rowId ?? Uuid::randomHex());
        $event->setEntityType($entityType);
        $event->setEntityId($entityId);
        $event->setProductNumber($productNumber);

        return $event;
    }

    /**
     * @param list<ChangelogEntity> $events
     */
    private static function searchResult(array $events, Criteria $criteria, Context $context): EntitySearchResult
    {
        return new EntitySearchResult(
            ChangelogEntity::class,
            count($events),
            new ChangelogCollection($events),
            new AggregationResultCollection(),
            $criteria,
            $context,
        );
    }

    private function createDefinition(string $entityName): EntityDefinition
    {
        $definition = new class($entityName) extends EntityDefinition {
            public function __construct(
                private readonly string $entityName,
            ) {
            }

            public function getEntityName(): string
            {
                return $this->entityName;
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([new AutoIncrementField()]);
            }
        };

        $definition->compile($this->createMock(DefinitionInstanceRegistry::class));

        return $definition;
    }
}

final class EntityChangelogJobHelperRecorder
{
    /**
     * @var array<int, array{0: string, 1: int, 2: bool}>
     */
    public array $marks = [];
}

readonly class EntityChangelogRecordingJobHelper extends JobHelper
{
    public function __construct(
        private EntityChangelogJobHelperRecorder $recorder,
    ) {
    }

    public function markChildGenerationState(string $jobId, int $count, bool $done): void
    {
        $this->recorder->marks[] = [$jobId, $count, $done];
    }
}
