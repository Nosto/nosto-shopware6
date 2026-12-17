<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Model\Operation;

use Nosto\NostoIntegration\Async\AffectedCategoryProductsSyncMessage;
use Nosto\NostoIntegration\Async\CategorySyncMessage;
use Nosto\NostoIntegration\Async\EntityChangelogSyncMessage;
use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\Async\ExchangeRateSyncMessage;
use Nosto\NostoIntegration\Async\MarketingPermissionSyncMessage;
use Nosto\NostoIntegration\Async\OrderSyncMessage;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Entity\Changelog\ChangelogEntity;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account\Provider as AccountProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Service\ChangelogClaimService;
use Nosto\NostoIntegration\Utils\NostoCriteriaFactory;
use Nosto\Scheduler\Model\Job\{
    GeneratingHandlerInterface,
    JobHandlerInterface,
    JobHelper,
    JobResult,
    Message\InfoMessage
};
use Nosto\Scheduler\Model\JobScheduler;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\{EqualsFilter};
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;

class EntityChangelogSyncHandler implements JobHandlerInterface, GeneratingHandlerInterface
{
    public const HANDLER_CODE = 'nosto-integration-entity-changelog-sync';

    private const BATCH_SIZE = 100;

    /**
     * Stops a run that can never finish because rows arrive faster than they are handled. Whatever
     * is left is picked up by the next scheduled run rather than holding a worker indefinitely.
     */
    private const MAX_BATCHES_PER_RUN = 1000;

    public function __construct(
        private readonly EntityRepository $entityChangelogRepository,
        private readonly EntityRepository $productRepository,
        private readonly JobScheduler $jobScheduler,
        private readonly JobHelper $jobHelper,
        private readonly ConfigProvider $configProvider,
        private readonly AccountProvider $accountProvider,
        private readonly ProductHelper $productHelper,
        private readonly LoggerInterface $logger,
        private readonly ChangelogClaimService $changelogClaimService,
    ) {
    }

    /**
     * @param EntityChangelogSyncMessage $message
     */
    public function execute(object $message): JobResult
    {
        $result = new JobResult();
        $shouldLogExtra = $this->shouldLogExtra();
        $syncStartedAt = $shouldLogExtra ? microtime(true) : null;
        $scheduledChildCount = 0;

        $this->jobHelper->markChildGenerationState($message->getJobId(), 0, false);

        $scheduledChildCount += $this->processMarketingPermissionEvents(
            $message->getContext(),
            $result,
            $message->getJobId(),
        );
        $scheduledChildCount += $this->processNewOrderEvents($message->getContext(), $result, $message->getJobId());
        $scheduledChildCount += $this->processUpdatedOrderEvents($message->getContext(), $result, $message->getJobId());
        $scheduledChildCount += $this->processProductEvents($message->getContext(), $result, $message->getJobId());
        $scheduledChildCount += $this->processCategoryEvents($message->getContext(), $result, $message->getJobId());
        $scheduledChildCount += $this->processDynamicCategoryProductStreamEvents(
            $message->getContext(),
            $result,
            $message->getJobId(),
        );
        $scheduledChildCount += $this->processCategoryProductAssignmentEvents(
            $message->getContext(),
            $result,
            $message->getJobId(),
        );
        if ($this->configProvider->isEnabledMultiCurrency()) {
            $scheduledChildCount += $this->processExchangeRateEvents(
                $message->getContext(),
                $result,
                $message->getJobId(),
            );
        }

        $this->jobHelper->markChildGenerationState($message->getJobId(), $scheduledChildCount, true);

        if ($shouldLogExtra && $syncStartedAt !== null) {
            $this->logDuration(
                $message->getContext(),
                'product_sync.changelog.execute',
                $syncStartedAt,
            );
        }

        return $result;
    }

    private function processMarketingPermissionEvents(Context $context, JobResult $result, string $parentJobId): int
    {
        $type = EventsWriter::NEWSLETTER_ENTITY_NAME;
        return $this->processEventBatches($context, $type, 'product_sync.changelog.newsletter', function (
            array $subscriberIds,
        ) use (
            $parentJobId,
            $result,
            $context
        ): int {
            $jobMessage = new MarketingPermissionSyncMessage(Uuid::randomHex(), $parentJobId, $subscriberIds, $context);
            $this->jobScheduler->schedule($jobMessage);
            $result->addMessage(new InfoMessage(
                sprintf(
                    'Job with payload of %s marketing permission updates has been scheduled.',
                    count($subscriberIds),
                ),
            ));

            return 1;
        }, $parentJobId);
    }

    private function processEventBatches(
        Context $context,
        string $entityType,
        string $metricPrefix,
        callable $processCallback,
        string $jobId,
    ): int {
        $shouldLogExtra = $this->shouldLogExtra();
        $batchIndex = 0;
        $eventCount = 0;
        $payloadCount = 0;
        $scheduledChildCount = 0;
        $iteratorStartedAt = $shouldLogExtra ? microtime(true) : null;
        $previousRowIds = null;
        $previousBatchSize = 0;
        $previousBatchDeleted = 0;

        $this->changelogClaimService->releaseFinishedJobClaims($entityType, $jobId);

        // Each batch claims the oldest pending rows, schedules them and removes exactly those rows,
        // so the next batch is always at the start of the result set. Paginating with an offset here
        // would skip one batch for every batch handled. Rows are collapsed per entity for the
        // payload, so an entity written several times within a batch is scheduled once.
        //
        // Rows are claimed before their sync is dispatched: a worker can load the data as soon as
        // the sync is dispatched, so a change written after that needs a row of its own instead of
        // relying on one that is about to be deleted.
        $heldRowsDrained = false;
        while (($events = $this->nextEventBatch($entityType, $jobId, $context, $heldRowsDrained))->count() > 0) {
            if ($batchIndex >= self::MAX_BATCHES_PER_RUN) {
                $this->changelogClaimService->release($entityType, $jobId);
                $this->logger->warning(
                    'Nosto: changelog run reached its batch limit, the rest is left for the next run.',
                    [
                        'entity_type' => $entityType,
                        'batch_count' => $batchIndex,
                        'event_count' => $eventCount,
                    ],
                );

                break;
            }

            $rowIds = array_values($events->getIds());

            // Safety net: every row read is deleted, so a row can only reappear in the next batch
            // if another run released it before the delete and this job claimed it again, or if its
            // delete did not take effect. Comparing whole batches would miss a single stuck row while
            // the rest of the batch keeps changing under concurrent writes.
            $repeated = $previousRowIds === null ? [] : array_intersect($rowIds, $previousRowIds);
            if ($repeated !== []) {
                $logContext = [
                    'entity_type' => $entityType,
                    'batch_size' => count($rowIds),
                    'repeated_rows' => count($repeated),
                    'previous_batch_size' => $previousBatchSize,
                    'previous_batch_deleted' => $previousBatchDeleted,
                ];
                // A short delete means another run released some of the previous batch's rows.
                if ($previousBatchDeleted === $previousBatchSize) {
                    $this->logger->error(
                        'Nosto: changelog rows were still present after deletion, aborting to avoid an endless loop.',
                        $logContext,
                    );
                } else {
                    $this->logger->warning(
                        'Nosto: changelog rows were released by another run, leaving them for the next run.',
                        $logContext,
                    );
                }
                $this->changelogClaimService->release($entityType, $jobId);

                break;
            }

            $previousRowIds = $rowIds;

            ++$batchIndex;
            $batchStartedAt = $shouldLogExtra ? microtime(true) : null;
            $ids = $this->getPayloadFromBatch($entityType, $this->collapsePerEntity($events));

            $batchEventCount = count($rowIds);
            $batchPayloadCount = count($ids);
            $eventCount += $batchEventCount;
            $payloadCount += $batchPayloadCount;

            try {
                $scheduledChildCount += $processCallback($ids);
            } catch (\Throwable $e) {
                // Hand the rows back, so the next run schedules what this one could not.
                $this->changelogClaimService->release($entityType, $jobId);

                throw $e;
            }

            $deleteStartedAt = $shouldLogExtra ? microtime(true) : null;
            $previousBatchSize = count($rowIds);
            $previousBatchDeleted = $this->deleteEvents($rowIds, $jobId);

            if ($shouldLogExtra && $deleteStartedAt !== null) {
                $this->logDuration(
                    $context,
                    $metricPrefix . '.delete',
                    $deleteStartedAt,
                    [
                        'entity_type' => $entityType,
                        'event_count' => $batchEventCount,
                    ],
                );
            }
            if ($shouldLogExtra && $batchStartedAt !== null) {
                $this->logDuration(
                    $context,
                    $metricPrefix . '.batch',
                    $batchStartedAt,
                    [
                        'entity_type' => $entityType,
                        'batch_index' => $batchIndex,
                        'event_count' => $batchEventCount,
                        'payload_count' => $batchPayloadCount,
                    ],
                );
            }
        }

        if ($shouldLogExtra && $iteratorStartedAt !== null && $batchIndex > 0) {
            $this->logDuration(
                $context,
                $metricPrefix . '.total',
                $iteratorStartedAt,
                [
                    'entity_type' => $entityType,
                    'batch_count' => $batchIndex,
                    'event_count' => $eventCount,
                    'payload_count' => $payloadCount,
                ],
            );
        }

        return $scheduledChildCount;
    }

    /**
     * Returns the next batch of rows this job holds, claiming the oldest pending rows when it holds none.
     */
    private function nextEventBatch(
        string $entityType,
        string $jobId,
        Context $context,
        bool &$heldRowsDrained,
    ): EntityCollection {
        // Rows the job already holds, e.g. from before its message was redelivered, are handled before
        // new ones are claimed, so a job that keeps crashing never holds more than one batch. Once they
        // are gone, every batch is claimed and then fully read, so the job holds nothing in between.
        if (!$heldRowsDrained) {
            $events = $this->fetchHeldEventBatch($entityType, $jobId, $context);
            if ($events->count() > 0) {
                return $events;
            }

            $heldRowsDrained = true;
        }

        $this->changelogClaimService->claimBatch($entityType, $jobId, self::BATCH_SIZE);

        return $this->fetchHeldEventBatch($entityType, $jobId, $context);
    }

    /**
     * Reads the oldest rows of one entity type that this job holds.
     *
     * Ordering is by primary key rather than by createdAt. Shopware generates UUIDv7, whose leading
     * bits are a millisecond timestamp, so the key is already in creation order - at a finer
     * resolution than createdAt, and without the ties a datetime column allows. InnoDB appends the
     * primary key to every secondary index, so the existing entity_type index serves this ordering
     * without a filesort.
     */
    private function fetchHeldEventBatch(string $entityType, string $jobId, Context $context): EntityCollection
    {
        $criteria = NostoCriteriaFactory::create('product_sync.changelog.batch');
        $criteria->addFilter(new EqualsFilter('entityType', $entityType));
        $criteria->addFilter(new EqualsFilter('claimedByJobId', $jobId));
        $criteria->addSorting(new FieldSorting('id', FieldSorting::ASCENDING));
        $criteria->setLimit(self::BATCH_SIZE);

        return $this->entityChangelogRepository->search($criteria, $context)->getEntities();
    }

    /**
     * Collapses a batch so an entity written several times within it is scheduled once.
     *
     * @return array<string, string|null> entity id => product number
     */
    private function collapsePerEntity(EntityCollection $events): array
    {
        $batch = [];
        /** @var ChangelogEntity $event */
        foreach ($events as $event) {
            // Rows arrive oldest first, so the last value seen is the most recent one in this batch.
            $batch[$event->getEntityId()] = $event->getProductNumber();
        }

        return $batch;
    }

    /**
     * @param array<string, string|null> $batch
     * @return array<string, string|null>|list<string>
     */
    private function getPayloadFromBatch(string $entityType, array $batch): array
    {
        if ($entityType !== ProductDefinition::ENTITY_NAME
            && $entityType !== EventsWriter::ORDER_ENTITY_PLACED_NAME
        ) {
            return array_keys($batch);
        }

        return $batch;
    }

    /**
     * Removes exactly the rows that were read, and only while this job still holds them.
     *
     * Deleting by entity id instead would also remove rows written after the read - losing changes
     * no later run would pick up - and would discard newer product numbers held by rows this batch
     * did not see. Bounding that by a MAX(id) watermark is not safe either: UUIDv7 carries the
     * writing host's clock, so a row written mid-run on a host running behind can sort below the
     * watermark and be deleted unprocessed. A row another run released in the meantime is kept,
     * because a change written since may rely on it.
     *
     * @param list<string> $rowIds
     *
     * @return int the number of rows deleted
     */
    private function deleteEvents(array $rowIds, string $jobId): int
    {
        return $this->changelogClaimService->deleteClaimed($rowIds, $jobId);
    }

    private function processNewOrderEvents(Context $context, JobResult $result, string $parentJobId): int
    {
        $type = EventsWriter::ORDER_ENTITY_PLACED_NAME;
        return $this->processEventBatches($context, $type, 'product_sync.changelog.order_placed', function (
            array $orderIds,
        ) use (
            $parentJobId,
            $result,
            $context
        ): int {
            $jobMessage = new OrderSyncMessage(
                Uuid::randomHex(),
                $parentJobId,
                $orderIds,
                [],
                $context,
                'New Order Sync Operation',
            );
            $this->jobScheduler->schedule($jobMessage);
            $result->addMessage(new InfoMessage(
                sprintf('Job with payload of %s new orders has been scheduled.', count($orderIds)),
            ));

            return 1;
        }, $parentJobId);
    }

    private function processUpdatedOrderEvents(Context $context, JobResult $result, string $parentJobId): int
    {
        $type = EventsWriter::ORDER_ENTITY_UPDATED_NAME;
        return $this->processEventBatches($context, $type, 'product_sync.changelog.order_updated', function (
            array $orderIds,
        ) use (
            $parentJobId,
            $result,
            $context
        ): int {
            $jobMessage = new OrderSyncMessage(
                Uuid::randomHex(),
                $parentJobId,
                [],
                $orderIds,
                $context,
                'Updated Order Sync Operation',
            );
            $this->jobScheduler->schedule($jobMessage);
            $result->addMessage(new InfoMessage(
                sprintf('Job with payload of %s updated orders has been scheduled.', count($orderIds)),
            ));

            return 1;
        }, $parentJobId);
    }

    private function processProductEvents(Context $context, JobResult $result, string $parentJobId): int
    {
        $type = EventsWriter::PRODUCT_ENTITY_NAME;
        return $this->processEventBatches($context, $type, 'product_sync.changelog.product', function (
            array $productIds,
        ) use (
            $parentJobId,
            $result,
            $context
        ): int {
            $accountCount = 0;
            foreach ($this->accountProvider->all($context) as $account) {
                // A variant is queued as itself when it moved to another parent, see ProductWrittenDeletedEvent.
                $jobMessage = new ProductSyncMessage(
                    Uuid::randomHex(),
                    $parentJobId,
                    $productIds,
                    $context,
                    null,
                    $account->getChannelId(),
                    $account->getLanguageId(),
                    deleteVariantsOfExcludedParents: true,
                );
                $this->jobScheduler->schedule($jobMessage);
                ++$accountCount;
            }

            $result->addMessage(new InfoMessage(
                sprintf(
                    'Job with payload of %s updated products has been scheduled for %s accounts.',
                    count($productIds),
                    $accountCount,
                ),
            ));

            return $accountCount;
        }, $parentJobId);
    }

    private function processCategoryEvents(Context $context, JobResult $result, string $parentJobId): int
    {
        $type = EventsWriter::CATEGORY_ENTITY_NAME;
        return $this->processEventBatches($context, $type, 'product_sync.changelog.category', function (
            array $categoryIds,
        ) use (
            $parentJobId,
            $result,
            $context
        ): int {
            $jobMessage = new CategorySyncMessage(Uuid::randomHex(), $parentJobId, $categoryIds, $context);
            $this->jobScheduler->schedule($jobMessage);
            $result->addMessage(new InfoMessage(
                sprintf('Job with payload of %s updated categories has been scheduled.', count($categoryIds)),
            ));

            return 1;
        }, $parentJobId);
    }

    private function processDynamicCategoryProductStreamEvents(
        Context $context,
        JobResult $result,
        string $parentJobId,
    ): int {
        $streamCount = 0;
        $scheduledJobCount = 0;
        $type = EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME;
        $this->processEventBatches(
            $context,
            $type,
            'product_sync.changelog.dynamic_category_product_stream',
            function (array $productStreamIds) use (
                $context,
                $parentJobId,
                &$scheduledJobCount,
                &$streamCount,
            ): int {
                // A stream seen again in a later batch of this run is synced again: its row was written
                // after the earlier sync was dispatched, so that sync may have loaded older data.
                $streamCount += count($productStreamIds);
                if ($productStreamIds === []) {
                    return 0;
                }

                $batchJobCount = 0;
                foreach ($productStreamIds as $productStreamId) {
                    $this->jobScheduler->schedule(new AffectedCategoryProductsSyncMessage(
                        Uuid::randomHex(),
                        $parentJobId,
                        AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM,
                        $productStreamId,
                        null,
                        $context,
                    ));
                    ++$batchJobCount;
                    ++$scheduledJobCount;
                }

                return $batchJobCount;
            },
            $parentJobId,
        );

        if ($streamCount > 0) {
            $result->addMessage(new InfoMessage(sprintf(
                'Product discovery jobs for %s dynamic product groups have been scheduled.',
                $streamCount,
            )));
        }

        return $scheduledJobCount;
    }

    private function processCategoryProductAssignmentEvents(
        Context $context,
        JobResult $result,
        string $parentJobId,
    ): int {
        $processedCategoryIds = [];
        $categoryCount = 0;
        $scheduledJobCount = 0;
        $type = EventsWriter::CATEGORY_PRODUCT_ASSIGNMENT_ENTITY_NAME;
        $this->processEventBatches(
            $context,
            $type,
            'product_sync.changelog.category_product_assignment',
            function (array $categoryIds) use (
                $context,
                $parentJobId,
                &$processedCategoryIds,
                &$scheduledJobCount,
                &$categoryCount,
            ): int {
                $newCategoryIds = [];
                foreach ($categoryIds as $categoryId) {
                    if (isset($processedCategoryIds[$categoryId])) {
                        continue;
                    }

                    $processedCategoryIds[$categoryId] = true;
                    $newCategoryIds[] = $categoryId;
                }

                $categoryCount += count($newCategoryIds);
                if ($newCategoryIds === []) {
                    return 0;
                }

                $batchJobCount = 0;
                foreach ($newCategoryIds as $categoryId) {
                    $this->jobScheduler->schedule(new AffectedCategoryProductsSyncMessage(
                        Uuid::randomHex(),
                        $parentJobId,
                        AffectedCategoryProductsSyncMessage::SOURCE_CATEGORY_ASSIGNMENT,
                        $categoryId,
                        null,
                        $context,
                    ));
                    ++$batchJobCount;
                    ++$scheduledJobCount;
                }

                return $batchJobCount;
            },
            $parentJobId,
        );

        if ($categoryCount > 0) {
            $result->addMessage(new InfoMessage(sprintf(
                'Product discovery jobs for explicitly assigned products from %s categories have been scheduled.',
                $categoryCount,
            )));
        }

        return $scheduledJobCount;
    }

    private function processExchangeRateEvents(Context $context, JobResult $result, string $parentJobId): int
    {
        $type = EventsWriter::EXCHANGE_RATE_ENTITY_NAME;
        return $this->processEventBatches($context, $type, 'product_sync.changelog.exchange_rate', function (
            array $exchangeRateIds,
        ) use (
            $parentJobId,
            $result,
            $context
        ): int {
            if (!$exchangeRateIds) {
                return 0;
            }

            $jobMessage = new ExchangeRateSyncMessage(Uuid::randomHex(), $parentJobId, $context);
            $this->jobScheduler->schedule($jobMessage);
            $result->addMessage(new InfoMessage(
                sprintf('Exchange rate sync scheduled due to %s currency change(s).', count($exchangeRateIds)),
            ));

            return 1;
        }, $parentJobId);
    }

    private function shouldLogExtra(): bool
    {
        return $this->configProvider->isEnabledProductSyncExtraLogging();
    }

    private function logDuration(
        Context $context,
        string $message,
        float $startTime,
        array $additionalContext = [],
    ): void {
        $durationMs = (microtime(true) - $startTime) * 1000;

        $this->logger->info($message, array_merge(
            $additionalContext,
            [
                'duration_ms' => round($durationMs, 2),
                'language_id' => $context->getLanguageId(),
                'currency_id' => $context->getCurrencyId(),
            ],
        ));
    }
}
