<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Model\Operation;

use Nosto\NostoIntegration\Async\CategorySyncMessage;
use Nosto\NostoIntegration\Async\FullCatalogSyncMessage;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Model\Nosto\Account\Provider as AccountProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Model\Operation\FullCatalogSyncHandler;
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
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Uuid\Uuid;

final class FullCatalogSyncHandlerTest extends TestCase
{
    public function testExecuteSchedulesBatchedProductAndCategoryChildJobs(): void
    {
        $context = Context::createDefaultContext();
        $message = new FullCatalogSyncMessage(Uuid::randomHex(), $context);

        $categoryRepository = $this->createMock(EntityRepository::class);
        $categoryRepository->method('getDefinition')->willReturn($this->createDefinition('category_test'));

        $productId1 = Uuid::randomHex();
        $productId2 = Uuid::randomHex();
        $productCalls = 0;

        // Products are paged with the DAL's own keyset iterator, one id per batch here.
        $productRepository = $this->createMock(EntityRepository::class);
        $productRepository->method('getDefinition')->willReturn($this->createDefinition('product_test'));
        $incrementFilters = [];
        $criteriaOffset = null;
        $productRepository->method('searchIds')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use (
                &$productCalls,
                &$incrementFilters,
                &$criteriaOffset,
                $productId1,
                $productId2
            ): IdSearchResult {
                ++$productCalls;

                // Record the cursor the iterator asked with, to prove it seeks rather than offsets.
                $criteriaOffset = $criteria->getOffset();
                $increment = $criteria->getFilters()['increment'] ?? null;
                $incrementFilters[] = $increment instanceof RangeFilter
                    ? ($increment->getParameter(RangeFilter::GT) ?? $increment->getParameter(RangeFilter::GTE))
                    : null;

                $rows = match ($productCalls) {
                    1 => [
                        $productId1 => 41,
                    ],
                    2 => [
                        $productId2 => 42,
                    ],
                    default => [],
                };

                $data = [];
                foreach ($rows as $id => $autoIncrement) {
                    $data[$id] = [
                        'primaryKey' => $id,
                        'data' => [
                            'autoIncrement' => $autoIncrement,
                        ],
                    ];
                }

                return new IdSearchResult(count($data), $data, $criteria, $context);
            },
        );

        // The id -> productNumber lookup is the ProductHelper's job, not the handler's.
        $productHelper = $this->createMock(ProductHelper::class);
        $productHelper->method('loadOrderNumberMapping')->willReturnCallback(
            static function (array $ids) use ($productId1, $productId2): array {
                $numbers = [
                    $productId1 => 'SW-DEMO-1',
                    $productId2 => 'SW-DEMO-2',
                ];
                $mapping = [];
                foreach ($ids as $id) {
                    if (isset($numbers[$id])) {
                        $mapping[$id] = $numbers[$id];
                    }
                }

                return $mapping;
            },
        );

        $categoryCalls = 0;
        $categoryId = Uuid::randomHex();
        $categoryRepository->method('searchIds')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use (&$categoryCalls, $categoryId): IdSearchResult {
                ++$categoryCalls;

                // Built through the constructor rather than IdSearchResult::fromIds(), which was
                // only added in a later 6.6 patch than the lowest version this plugin supports.
                $data = $categoryCalls === 1
                    ? [
                        $categoryId => [
                            'primaryKey' => $categoryId,
                            'data' => [],
                        ],
                    ]
                    : [];

                return new IdSearchResult(count($data), $data, $criteria, $context);
            },
        );

        $scheduledMessages = [];
        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('schedule')->willReturnCallback(
            static function (object $job) use (&$scheduledMessages): void {
                $scheduledMessages[] = $job;
            },
        );

        $jobHelperRecorder = new FullCatalogJobHelperRecorder();
        $jobHelper = new FullCatalogRecordingJobHelper($jobHelperRecorder);

        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('getBatchSize')->willReturn(1);
        $configProvider->method('isEnabledProductSyncExtraLogging')->willReturn(false);
        $configProvider->method('isEnabledMultiCurrency')->willReturn(false);

        $account = $this->createMock(Account::class);
        $account->method('getChannelId')->willReturn('channel-id');
        $account->method('getLanguageId')->willReturn('language-id');

        $accountProvider = $this->createMock(AccountProvider::class);
        $accountProvider->method('all')->willReturn([$account]);

        $handler = new FullCatalogSyncHandler(
            $productRepository,
            $categoryRepository,
            $jobScheduler,
            $jobHelper,
            $configProvider,
            $accountProvider,
            $productHelper,
            $this->createMock(LoggerInterface::class),
        );

        $result = $handler->execute($message);

        self::assertInstanceOf(JobResult::class, $result);
        self::assertCount(3, $scheduledMessages);
        self::assertInstanceOf(ProductSyncMessage::class, $scheduledMessages[0]);
        self::assertInstanceOf(ProductSyncMessage::class, $scheduledMessages[1]);
        self::assertInstanceOf(CategorySyncMessage::class, $scheduledMessages[2]);
        self::assertSame(['SW-DEMO-1'], array_values($scheduledMessages[0]->getProductIds()));
        self::assertSame(['SW-DEMO-2'], array_values($scheduledMessages[1]->getProductIds()));
        self::assertFalse($scheduledMessages[0]->isDeleteVariantsOfExcludedParents());
        self::assertFalse($scheduledMessages[1]->isDeleteVariantsOfExcludedParents());
        self::assertSame([$categoryId], array_values($scheduledMessages[2]->getCategoryIds()));
        // Keyset, not offset: the first read starts at the bottom, each later read seeks past the
        // previous batch's highest auto-increment, and the offset never moves.
        self::assertSame([0, 41, 42], $incrementFilters);
        self::assertNull($criteriaOffset, 'keyset paging never touches the offset');

        self::assertSame(3, $jobHelperRecorder->marks[1][1]);
        self::assertTrue($jobHelperRecorder->marks[1][2]);
    }

    private function createDefinition(string $entityName): EntityDefinition
    {
        $definition = new class() extends EntityDefinition {
            public string $entityName;

            public function getEntityName(): string
            {
                return $this->entityName;
            }

            protected function defineFields(): FieldCollection
            {
                // product and category both declare this; RepositoryIterator only takes its
                // keyset path when the definition has it.
                return new FieldCollection([new AutoIncrementField()]);
            }
        };
        $definition->entityName = $entityName;

        $definition->compile($this->createMock(DefinitionInstanceRegistry::class));

        return $definition;
    }
}

final class FullCatalogJobHelperRecorder
{
    /**
     * @var array<int, array{0: string, 1: int, 2: bool}>
     */
    public array $marks = [];
}

readonly class FullCatalogRecordingJobHelper extends JobHelper
{
    public function __construct(
        private FullCatalogJobHelperRecorder $recorder,
    ) {
    }

    public function markChildGenerationState(string $jobId, int $count, bool $done): void
    {
        $this->recorder->marks[] = [$jobId, $count, $done];
    }
}
