<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\EventListener;

use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\Service\ProductStreamSnapshotStore;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\ProductStream\Event\ProductStreamIndexerEvent as ShopwareProductStreamIndexerEvent;
use Shopware\Core\Content\ProductStream\ProductStreamDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

class ProductStreamIndexerEvent implements EventSubscriberInterface
{
    public function __construct(
        private readonly EventsWriter $eventsWriter,
        private readonly ProductStreamSnapshotStore $productStreamSnapshotStore,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ShopwareProductStreamIndexerEvent::class => 'onProductStreamIndexed',
            EntityWriteEvent::class => 'beforeProductStreamWrite',
        ];
    }

    /**
     * Keep the mapping that exists before Shopware recalculates a stream. The indexer replaces
     * that mapping, so former stream members cannot be found afterwards through streams.id.
     */
    public function beforeProductStreamWrite(EntityWriteEvent $event): void
    {
        $productStreamIds = array_values(array_filter(
            $event->getIds(ProductStreamDefinition::ENTITY_NAME),
            static fn (mixed $id): bool => is_string($id) && Uuid::isValid($id),
        ));
        if ($productStreamIds === []) {
            return;
        }

        try {
            $this->productStreamSnapshotStore->snapshot($productStreamIds);
        } catch (Throwable $e) {
            $this->logException($e);
        }
    }

    public function onProductStreamIndexed(ShopwareProductStreamIndexerEvent $event): void
    {
        foreach ($event->getIds() as $productStreamId) {
            try {
                $this->eventsWriter->writeEvent(
                    EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                    $productStreamId,
                    $event->getContext(),
                );
            } catch (Throwable $e) {
                $this->logException($e);
            }
        }
    }

    private function logException(Throwable $e): void
    {
        $this->logger->error(
            'Nosto: could not queue products of a changed dynamic product group.',
            [
                'error' => $e->getMessage(),
            ],
        );
    }
}
