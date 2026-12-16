<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Model\Operation;

use Nosto\NostoIntegration\Async\AffectedCategoryProductsSyncMessage;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account\Provider as AccountProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Service\JobGenerationStateUpdater;
use Nosto\NostoIntegration\Service\ProductStreamSnapshotStore;
use Nosto\NostoIntegration\Utils\NostoCriteriaFactory;
use Nosto\Scheduler\Model\Job\{JobHandlerInterface, JobResult, Message\InfoMessage};
use Nosto\Scheduler\Model\JobScheduler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\{EqualsFilter, RangeFilter};
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;

class AffectedCategoryProductsSyncHandler implements JobHandlerInterface
{
    public const HANDLER_CODE = 'nosto-integration-affected-category-products-sync';

    private const DEFAULT_BATCH_SIZE = 100;

    public function __construct(
        private readonly EntityRepository $productRepository,
        private readonly JobScheduler $jobScheduler,
        private readonly JobGenerationStateUpdater $jobGenerationStateUpdater,
        private readonly ProductStreamSnapshotStore $productStreamSnapshotStore,
        private readonly ConfigProvider $configProvider,
        private readonly AccountProvider $accountProvider,
        private readonly ProductHelper $productHelper,
    ) {
    }

    /**
     * @param AffectedCategoryProductsSyncMessage $message
     */
    public function execute(object $message): JobResult
    {
        $result = new JobResult();
        $context = $message->getContext();
        $accounts = $this->accountProvider->all($context);
        if ($accounts === []) {
            $this->deleteSnapshot($message);

            return $result;
        }

        $batchSize = $this->configProvider->getBatchSize();
        $batchSize = $batchSize < 1 ? self::DEFAULT_BATCH_SIZE : $batchSize;
        $childCount = 0;

        try {
            [$productIds, $lastAutoIncrement] = $this->findProductIds($message, $batchSize, $context);

            if ($productIds !== []) {
                $productNumberMapping = $this->productHelper->loadOrderNumberMapping($productIds, $context);
                foreach ($accounts as $account) {
                    if ($productNumberMapping === []) {
                        break;
                    }

                    $this->jobScheduler->schedule(new ProductSyncMessage(
                        Uuid::randomHex(),
                        $message->getParentJobId(),
                        $productNumberMapping,
                        $context,
                        null,
                        $account->getChannelId(),
                        $account->getLanguageId(),
                    ));
                    ++$childCount;
                }

                $result->addMessage(new InfoMessage(sprintf(
                    'Job with payload of %s affected products has been scheduled for %s accounts.',
                    count($productNumberMapping),
                    count($accounts),
                )));
            }

            if (count($productIds) === $batchSize) {
                $lastProductId = false;
                if ($message->getSourceType() === AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM_SNAPSHOT) {
                    $lastProductId = end($productIds);
                    $lastAutoIncrement = null;
                }

                if ($lastAutoIncrement !== null || $lastProductId !== false) {
                    $this->jobScheduler->schedule(new AffectedCategoryProductsSyncMessage(
                        Uuid::randomHex(),
                        $message->getParentJobId(),
                        $message->getSourceType(),
                        $message->getSourceId(),
                        is_int($lastAutoIncrement) || ctype_digit((string) $lastAutoIncrement)
                            ? (int) $lastAutoIncrement
                            : null,
                        is_string($lastProductId) ? $lastProductId : null,
                        $context,
                    ));
                    ++$childCount;
                }
            }

            if ($message->getSourceType() === AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM_SNAPSHOT
                && count($productIds) < $batchSize) {
                $this->deleteSnapshot($message);
            }

            return $result;
        } finally {
            $this->jobGenerationStateUpdater->addExpectedChildCount($message->getParentJobId(), $childCount);
        }
    }

    private function createCriteria(AffectedCategoryProductsSyncMessage $message, int $batchSize): Criteria
    {
        $criteria = NostoCriteriaFactory::create('product_sync.affected_category_products');
        $criteria->setLimit($batchSize);
        $criteria->addSorting(new FieldSorting('autoIncrement', FieldSorting::ASCENDING));

        $field = match ($message->getSourceType()) {
            AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM => 'streams.id',
            AffectedCategoryProductsSyncMessage::SOURCE_CATEGORY_ASSIGNMENT => 'categories.id',
            default => throw new \InvalidArgumentException('Unknown affected category product source type.'),
        };
        $criteria->addFilter(new EqualsFilter($field, $message->getSourceId()));

        if ($message->getLastAutoIncrement() !== null) {
            $criteria->addFilter(new RangeFilter('autoIncrement', [
                RangeFilter::GT => $message->getLastAutoIncrement(),
            ]));
        }

        return $criteria;
    }

    /**
     * @return array{list<string>, int|null}
     */
    private function findProductIds(
        AffectedCategoryProductsSyncMessage $message,
        int $batchSize,
        Context $context,
    ): array {
        if ($message->getSourceType() === AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM_SNAPSHOT) {
            return [$this->productStreamSnapshotStore->findFormerProductIds(
                $message->getSourceId(),
                $message->getLastProductId(),
                $batchSize,
            ), null];
        }

        $productSearchResult = $this->productRepository->searchIds(
            $this->createCriteria($message, $batchSize),
            $context,
        );
        $productIds = $productSearchResult->getIds();
        $lastProductId = end($productIds);
        $lastAutoIncrement = is_string($lastProductId)
            ? $productSearchResult->getDataFieldOfId($lastProductId, 'autoIncrement')
            : null;

        return [$productIds, is_int($lastAutoIncrement) || ctype_digit((string) $lastAutoIncrement)
            ? (int) $lastAutoIncrement
            : null];
    }

    private function deleteSnapshot(AffectedCategoryProductsSyncMessage $message): void
    {
        if ($message->getSourceType() !== AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM_SNAPSHOT) {
            return;
        }

        $this->productStreamSnapshotStore->delete($message->getSourceId());
    }
}
