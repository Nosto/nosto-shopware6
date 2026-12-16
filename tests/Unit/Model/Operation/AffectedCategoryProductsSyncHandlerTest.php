<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Model\Operation;

use Nosto\NostoIntegration\Async\AffectedCategoryProductsSyncMessage;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Model\Nosto\Account\Provider as AccountProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Model\Operation\AffectedCategoryProductsSyncHandler;
use Nosto\NostoIntegration\Service\JobGenerationStateUpdater;
use Nosto\NostoIntegration\Service\ProductStreamSnapshotStore;
use Nosto\Scheduler\Model\JobScheduler;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Uuid\Uuid;

final class AffectedCategoryProductsSyncHandlerTest extends TestCase
{
    public function testMovedCategoryStreamSchedulesOnePageAndContinuation(): void
    {
        $context = Context::createDefaultContext();
        $streamId = Uuid::randomHex();
        $firstProductId = Uuid::randomHex();
        $secondProductId = Uuid::randomHex();
        $message = new AffectedCategoryProductsSyncMessage(
            Uuid::randomHex(),
            Uuid::randomHex(),
            AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM,
            $streamId,
            null,
            null,
            $context,
        );
        $productRepository = $this->createMock(EntityRepository::class);
        $productRepository->expects(self::once())->method('searchIds')->willReturnCallback(
            static function (Criteria $criteria, Context $callContext) use (
                $context,
                $streamId,
                $firstProductId,
                $secondProductId,
            ): IdSearchResult {
                self::assertSame($context, $callContext);
                self::assertSame(2, $criteria->getLimit());
                $filter = $criteria->getFilters()[0] ?? null;
                self::assertInstanceOf(EqualsFilter::class, $filter);
                self::assertSame('streams.id', $filter->getField());
                self::assertSame($streamId, $filter->getValue());

                return new IdSearchResult(2, [
                    $firstProductId => [
                        'primaryKey' => $firstProductId,
                        'data' => [
                            'autoIncrement' => 10,
                        ],
                    ],
                    $secondProductId => [
                        'primaryKey' => $secondProductId,
                        'data' => [
                            'autoIncrement' => 20,
                        ],
                    ],
                ], $criteria, $callContext);
            },
        );
        $productHelper = $this->createMock(ProductHelper::class);
        $productHelper->expects(self::once())->method('loadOrderNumberMapping')->willReturn([
            $firstProductId => 'SW-1',
            $secondProductId => 'SW-2',
        ]);
        $scheduled = [];

        $this->handler($productRepository, $productHelper, $scheduled, 2)->execute($message);

        self::assertCount(2, $scheduled);
        self::assertInstanceOf(ProductSyncMessage::class, $scheduled[0]);
        self::assertSame($message->getParentJobId(), $scheduled[0]->getParentJobId());
        self::assertSame([
            $firstProductId => 'SW-1',
            $secondProductId => 'SW-2',
        ], $scheduled[0]->getProductIds());
        self::assertInstanceOf(AffectedCategoryProductsSyncMessage::class, $scheduled[1]);
        self::assertSame($message->getParentJobId(), $scheduled[1]->getParentJobId());
        self::assertSame($streamId, $scheduled[1]->getSourceId());
        self::assertSame(20, $scheduled[1]->getLastAutoIncrement());
    }

    public function testRetainedManualAssignmentsUseCategoryMembership(): void
    {
        $context = Context::createDefaultContext();
        $categoryId = Uuid::randomHex();
        $productId = Uuid::randomHex();
        $message = new AffectedCategoryProductsSyncMessage(
            Uuid::randomHex(),
            Uuid::randomHex(),
            AffectedCategoryProductsSyncMessage::SOURCE_CATEGORY_ASSIGNMENT,
            $categoryId,
            null,
            null,
            $context,
        );
        $productRepository = $this->createMock(EntityRepository::class);
        $productRepository->expects(self::once())->method('searchIds')->willReturnCallback(
            static function (Criteria $criteria, Context $callContext) use ($categoryId, $productId): IdSearchResult {
                $filter = $criteria->getFilters()[0] ?? null;
                self::assertInstanceOf(EqualsFilter::class, $filter);
                self::assertSame('categories.id', $filter->getField());
                self::assertSame($categoryId, $filter->getValue());

                return new IdSearchResult(1, [
                    $productId => [
                        'primaryKey' => $productId,
                        'data' => [
                            'autoIncrement' => 10,
                        ],
                    ],
                ], $criteria, $callContext);
            },
        );
        $productHelper = $this->createMock(ProductHelper::class);
        $productHelper->expects(self::once())->method('loadOrderNumberMapping')->willReturn([
            $productId => 'SW-1',
        ]);
        $scheduled = [];

        $this->handler($productRepository, $productHelper, $scheduled, 2)->execute($message);

        self::assertCount(1, $scheduled);
        self::assertInstanceOf(ProductSyncMessage::class, $scheduled[0]);
        self::assertSame([
            $productId => 'SW-1',
        ], $scheduled[0]->getProductIds());
    }

    public function testCountsScheduledChildrenWhenLaterSchedulingFails(): void
    {
        $context = Context::createDefaultContext();
        $productId = Uuid::randomHex();
        $message = new AffectedCategoryProductsSyncMessage(
            Uuid::randomHex(),
            Uuid::randomHex(),
            AffectedCategoryProductsSyncMessage::SOURCE_PRODUCT_STREAM,
            Uuid::randomHex(),
            null,
            null,
            $context,
        );
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('searchIds')->willReturn(new IdSearchResult(1, [
            $productId => [
                'primaryKey' => $productId,
                'data' => [
                    'autoIncrement' => 10,
                ],
            ],
        ], new Criteria(), $context));
        $productHelper = $this->createMock(ProductHelper::class);
        $productHelper->method('loadOrderNumberMapping')->willReturn([
            $productId => 'SW-1',
        ]);
        $stateUpdater = $this->createMock(JobGenerationStateUpdater::class);
        $stateUpdater->expects(self::once())
            ->method('addExpectedChildCount')
            ->with($message->getParentJobId(), 1);
        $scheduled = [];
        $firstAccount = $this->account('first-channel', 'first-language');
        $secondAccount = $this->account('second-channel', 'second-language');

        $this->expectException(\RuntimeException::class);
        $this->handler(
            $repository,
            $productHelper,
            $scheduled,
            2,
            $stateUpdater,
            [$firstAccount, $secondAccount],
            static function (int $attempt): void {
                if ($attempt === 2) {
                    throw new \RuntimeException('queue down');
                }
            },
        )->execute($message);
    }

    /**
     * @param list<object> $scheduled
     */
    private function handler(
        EntityRepository $productRepository,
        ProductHelper $productHelper,
        array &$scheduled,
        int $batchSize,
        ?JobGenerationStateUpdater $stateUpdater = null,
        ?array $accounts = null,
        ?callable $onSchedule = null,
    ): AffectedCategoryProductsSyncHandler {
        $account = $this->account('channel-id', 'language-id');
        $accountProvider = $this->createMock(AccountProvider::class);
        $accountProvider->method('all')->willReturn($accounts ?? [$account]);
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('getBatchSize')->willReturn($batchSize);
        $jobScheduler = $this->createMock(JobScheduler::class);
        $jobScheduler->method('schedule')->willReturnCallback(
            static function (object $message) use (&$scheduled, $onSchedule): void {
                if ($onSchedule !== null) {
                    $onSchedule(count($scheduled) + 1);
                }
                $scheduled[] = $message;
            },
        );

        return new AffectedCategoryProductsSyncHandler(
            $productRepository,
            $jobScheduler,
            $stateUpdater ?? $this->createMock(JobGenerationStateUpdater::class),
            $this->createMock(ProductStreamSnapshotStore::class),
            $configProvider,
            $accountProvider,
            $productHelper,
        );
    }

    private function account(string $channelId, string $languageId): Account
    {
        $account = $this->createMock(Account::class);
        $account->method('getChannelId')->willReturn($channelId);
        $account->method('getLanguageId')->willReturn($languageId);

        return $account;
    }
}
