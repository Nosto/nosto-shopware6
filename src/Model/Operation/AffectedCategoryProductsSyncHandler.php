<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Model\Operation;

use Nosto\NostoIntegration\Async\AffectedCategoryProductsSyncMessage;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account\Provider as AccountProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Utils\NostoCriteriaFactory;
use Nosto\Scheduler\Model\Job\{GeneratingHandlerInterface, JobHandlerInterface, JobHelper, JobResult, Message\InfoMessage};
use Nosto\Scheduler\Model\JobScheduler;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\{EqualsFilter, RangeFilter};
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;

class AffectedCategoryProductsSyncHandler implements JobHandlerInterface, GeneratingHandlerInterface
{
    public const HANDLER_CODE = 'nosto-integration-affected-category-products-sync';

    private const DEFAULT_BATCH_SIZE = 100;

    public function __construct(
        private readonly EntityRepository $productRepository,
        private readonly JobScheduler $jobScheduler,
        private readonly JobHelper $jobHelper,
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
        $this->jobHelper->markChildGenerationState($message->getJobId(), 0, false);

        $accounts = $this->accountProvider->all($context);
        if ($accounts === []) {
            $this->jobHelper->markChildGenerationState($message->getJobId(), 0, true);

            return $result;
        }

        $batchSize = $this->configProvider->getBatchSize();
        $batchSize = $batchSize < 1 ? self::DEFAULT_BATCH_SIZE : $batchSize;
        $criteria = $this->createCriteria($message, $batchSize);
        $productSearchResult = $this->productRepository->searchIds($criteria, $context);
        $productIds = $productSearchResult->getIds();
        $childCount = 0;

        if ($productIds !== []) {
            $productNumberMapping = $this->productHelper->loadOrderNumberMapping($productIds, $context);
            foreach ($accounts as $account) {
                if ($productNumberMapping === []) {
                    break;
                }

                $this->jobScheduler->schedule(new ProductSyncMessage(
                    Uuid::randomHex(),
                    $message->getJobId(),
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
            $lastProductId = end($productIds);
            $lastAutoIncrement = is_string($lastProductId)
                ? $productSearchResult->getDataFieldOfId($lastProductId, 'autoIncrement')
                : null;

            if (is_int($lastAutoIncrement) || ctype_digit((string) $lastAutoIncrement)) {
                $this->jobScheduler->schedule(new AffectedCategoryProductsSyncMessage(
                    Uuid::randomHex(),
                    $message->getJobId(),
                    $message->getSourceType(),
                    $message->getSourceId(),
                    (int) $lastAutoIncrement,
                    $context,
                ));
                ++$childCount;
            }
        }

        $this->jobHelper->markChildGenerationState($message->getJobId(), $childCount, true);

        return $result;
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
}
