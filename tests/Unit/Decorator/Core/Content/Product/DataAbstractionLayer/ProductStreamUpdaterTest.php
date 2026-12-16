<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Decorator\Core\Content\Product\DataAbstractionLayer;

use Nosto\NostoIntegration\Decorator\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater;
use Nosto\NostoIntegration\Model\ProductStream\DynamicCategoryProducts;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Content\Product\DataAbstractionLayer\AbstractProductStreamUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamMappingIndexingMessage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;

final class ProductStreamUpdaterTest extends TestCase
{
    public function testQueuesProductsThatJoinedOrLeftTheGroup(): void
    {
        $context = Context::createDefaultContext();
        $message = new ProductStreamMappingIndexingMessage('stream-id', null, $context);
        $decorated = $this->createMock(AbstractProductStreamUpdater::class);
        $decorated->expects(self::once())->method('handle')->with($message);

        $products = $this->createMock(DynamicCategoryProducts::class);
        $products->method('isUsedByDynamicCategory')->with('stream-id')->willReturn(true);
        $products->expects(self::exactly(2))
            ->method('getProductIds')
            ->with('stream-id')
            ->willReturnOnConsecutiveCalls(['kept', 'removed'], ['kept', 'added']);
        $products->expects(self::once())
            ->method('queueMembershipChange')
            ->with('stream-id', ['kept', 'removed'], ['kept', 'added'], $context);

        (new ProductStreamUpdater($decorated, $products, $this->createMock(LoggerInterface::class)))
            ->handle($message);
    }

    public function testSkipsGroupsNotShownByAnyDynamicCategory(): void
    {
        $message = new ProductStreamMappingIndexingMessage('stream-id', null, Context::createDefaultContext());
        $decorated = $this->createMock(AbstractProductStreamUpdater::class);
        $decorated->expects(self::once())->method('handle')->with($message);

        $products = $this->createMock(DynamicCategoryProducts::class);
        $products->method('isUsedByDynamicCategory')->willReturn(false);
        $products->expects(self::never())->method('getProductIds');
        $products->expects(self::never())->method('queueMembershipChange');

        (new ProductStreamUpdater($decorated, $products, $this->createMock(LoggerInterface::class)))
            ->handle($message);
    }

    public function testPassesOtherMessagesThrough(): void
    {
        $message = new EntityIndexingMessage(['id'], null, Context::createDefaultContext());
        $decorated = $this->createMock(AbstractProductStreamUpdater::class);
        $decorated->expects(self::once())->method('handle')->with($message);

        $products = $this->createMock(DynamicCategoryProducts::class);
        $products->expects(self::never())->method('isUsedByDynamicCategory');

        (new ProductStreamUpdater($decorated, $products, $this->createMock(LoggerInterface::class)))
            ->handle($message);
    }

    public function testNostoErrorsDoNotBreakShopwareIndexing(): void
    {
        $message = new ProductStreamMappingIndexingMessage('stream-id', null, Context::createDefaultContext());
        $decorated = $this->createMock(AbstractProductStreamUpdater::class);
        $decorated->expects(self::once())->method('handle')->with($message);

        $products = $this->createMock(DynamicCategoryProducts::class);
        $products->method('isUsedByDynamicCategory')->willThrowException(new RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new ProductStreamUpdater($decorated, $products, $logger))->handle($message);
    }

    public function testForwardsUpdateProducts(): void
    {
        $context = Context::createDefaultContext();
        $decorated = $this->createMock(AbstractProductStreamUpdater::class);
        $decorated->expects(self::once())->method('updateProducts')->with(['product-id'], $context);
        $decorated->method('getName')->willReturn('product_stream_mapping.indexer');

        $updater = new ProductStreamUpdater(
            $decorated,
            $this->createMock(DynamicCategoryProducts::class),
            $this->createMock(LoggerInterface::class),
        );
        $updater->updateProducts(['product-id'], $context);

        self::assertSame('product_stream_mapping.indexer', $updater->getName());
        self::assertSame($decorated, $updater->getDecorated());
    }
}
