<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\EventListener;

use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\EventListener\ProductStreamIndexerEvent;
use Nosto\NostoIntegration\Service\ProductStreamSnapshotStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Content\ProductStream\Event\ProductStreamIndexerEvent as ShopwareProductStreamIndexerEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;

final class ProductStreamIndexerEventTest extends TestCase
{
    public function testWritesDynamicCategoryProductStreamEvents(): void
    {
        $context = Context::createDefaultContext();
        $productStreamIds = [Uuid::randomHex(), Uuid::randomHex()];
        $event = new ShopwareProductStreamIndexerEvent($productStreamIds, $context);
        $calls = [];
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->method('writeEvent')->willReturnCallback(
            static function (string $entityType, string $entityId, Context $callContext) use (&$calls): void {
                $calls[] = [$entityType, $entityId, $callContext];
            },
        );

        (new ProductStreamIndexerEvent(
            $eventsWriter,
            $this->createMock(ProductStreamSnapshotStore::class),
            $this->createMock(LoggerInterface::class),
        ))->onProductStreamIndexed(
            $event,
        );

        self::assertSame([
            [EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $productStreamIds[0], $context],
            [EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $productStreamIds[1], $context],
        ], $calls);
    }

    public function testSnapshotsExistingStreamMembershipBeforeItIsReindexed(): void
    {
        $context = Context::createDefaultContext();
        $productStreamId = Uuid::randomHex();
        $snapshotStore = $this->createMock(ProductStreamSnapshotStore::class);
        $snapshotStore->expects(self::once())->method('snapshot')->with([$productStreamId]);

        $listener = new ProductStreamIndexerEvent(
            $this->createMock(EventsWriter::class),
            $snapshotStore,
            $this->createMock(LoggerInterface::class),
        );
        $event = $this->createMock(\Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent::class);
        $event->method('getIds')->willReturn([$productStreamId]);
        $event->method('getContext')->willReturn($context);

        $listener->beforeProductStreamWrite($event);
    }

    public function testSnapshotFailureDoesNotBlockProductStreamSave(): void
    {
        $productStreamId = Uuid::randomHex();
        $snapshotStore = $this->createMock(ProductStreamSnapshotStore::class);
        $snapshotStore->method('snapshot')->willThrowException(new RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        $event = $this->createMock(\Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent::class);
        $event->method('getIds')->willReturn([$productStreamId]);

        (new ProductStreamIndexerEvent(
            $this->createMock(EventsWriter::class),
            $snapshotStore,
            $logger,
        ))->beforeProductStreamWrite($event);
    }

    public function testQueueFailureDoesNotBlockIndexing(): void
    {
        $context = Context::createDefaultContext();
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->method('writeEvent')->willThrowException(new RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new ProductStreamIndexerEvent(
            $eventsWriter,
            $this->createMock(ProductStreamSnapshotStore::class),
            $logger,
        ))->onProductStreamIndexed(new ShopwareProductStreamIndexerEvent([Uuid::randomHex()], $context));
    }
}
