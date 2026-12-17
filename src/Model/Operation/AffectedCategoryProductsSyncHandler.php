<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Model\Operation;

use Nosto\NostoIntegration\Async\AffectedCategoryProductsSyncMessage;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account\Provider as AccountProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Service\JobGenerationStateUpdater;
use Nosto\NostoIntegration\Utils\NostoCriteriaFactory;
use Nosto\Scheduler\Model\Job\{JobHandlerInterface, JobResult};
use Nosto\Scheduler\Model\JobScheduler;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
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
        private readonly ConfigProvider $configProvider,
        private readonly AccountProvider $accountProvider,
        private readonly ProductHelper $productHelper,
    ) {
    }

    public function execute(object $message): JobResult
    {
        $context = $message->getContext();
        $accounts = $this->accountProvider->all($context);
        $batchSize = max(1, $this->configProvider->getBatchSize() ?: self::DEFAULT_BATCH_SIZE);
        $criteria = NostoCriteriaFactory::create('product_sync.affected_category_products');
        $criteria->setLimit($batchSize);
        $criteria->addSorting(new FieldSorting('autoIncrement', FieldSorting::ASCENDING));
        $criteria->addFilter(new EqualsFilter(
            $message->getSourceType() === AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM ? 'streams.id' : 'categories.id',
            $message->getSourceId(),
        ));
        if ($message->getLastAutoIncrement() !== null) {
            $criteria->addFilter(new RangeFilter('autoIncrement', [
                RangeFilter::GT => $message->getLastAutoIncrement(),
            ]));
        }
        $result = $this->productRepository->searchIds($criteria, $context);
        $ids = $result->getIds();
        $children = 0;
        foreach ($accounts as $account) {
            $mapping = $this->productHelper->loadParentOrderNumberMapping($ids, $context);
            if ($mapping === []) {
                break;
            }
            $this->jobScheduler->schedule(
                new ProductSyncMessage(
                    Uuid::randomHex(),
                    $message->getParentJobId(),
                    $mapping,
                    $context,
                    null,
                    $account->getChannelId(),
                    $account->getLanguageId(),
                ),
            );
            ++$children;
        }
        if (count($ids) === $batchSize) {
            $lastId = end($ids);
            $last = is_string($lastId) ? $result->getDataFieldOfId($lastId, 'autoIncrement') : null;
            if (is_int($last) || ctype_digit((string) $last)) {
                $this->jobScheduler->schedule(
                    new AffectedCategoryProductsSyncMessage(
                        Uuid::randomHex(),
                        $message->getParentJobId(),
                        $message->getSourceType(),
                        $message->getSourceId(),
                        (int) $last,
                        $context,
                    ),
                );
                ++$children;
            }
        }
        $this->jobGenerationStateUpdater->addExpectedChildCount($message->getParentJobId(), $children);

        return new JobResult();
    }
}
