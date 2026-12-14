<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\EventListener;

use Nosto\NostoIntegration\Async\EventsWriter;
use Shopware\Core\Content\ProductStream\Event\ProductStreamIndexerEvent as ShopwareProductStreamIndexerEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class ProductStreamIndexerEvent implements EventSubscriberInterface
{
    public function __construct(
        private readonly EventsWriter $eventsWriter,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ShopwareProductStreamIndexerEvent::class => 'onProductStreamIndexed',
        ];
    }

    public function onProductStreamIndexed(ShopwareProductStreamIndexerEvent $event): void
    {
        foreach ($event->getIds() as $productStreamId) {
            $this->eventsWriter->writeEvent(
                EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                $productStreamId,
                $event->getContext(),
            );
        }
    }
}
