<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Async;

use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Utils\NostoCriteriaFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

class EventsWriter
{
    public const ORDER_ENTITY_PLACED_NAME = 'order_placed';

    public const ORDER_ENTITY_UPDATED_NAME = 'order_updated';

    public const NEWSLETTER_ENTITY_NAME = 'newsletter';

    public const PRODUCT_ENTITY_NAME = 'product';

    public const CATEGORY_ENTITY_NAME = 'category';

    public const DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME = 'dynamic_category_product_stream';

    public const EXCHANGE_RATE_ENTITY_NAME = 'exchange_rate';

    public function __construct(
        private readonly EntityRepository $changelogRepository,
        private readonly Connection $connection,
    ) {
    }

    public function writeEvent(string $name, string $id, Context $context, ?string $productNumber = null): void
    {
        // Inside a transaction (an import, or a delete) the change is not visible to other connections
        // yet: a sync could claim a pending row and load older data before it commits. A row of its own
        // commits together with the change instead.
        if (!$this->connection->isTransactionActive() && $this->hasPendingEvent($name, $id, $context, $productNumber)) {
            return;
        }

        $this->changelogRepository->create([[
            'entityType' => $name,
            'entityId' => $id,
            'productNumber' => $productNumber,
        ]], $context);
    }

    private function hasPendingEvent(string $name, string $id, Context $context, ?string $productNumber): bool
    {
        // A claimed row's sync may already have loaded older data, so only an unclaimed row covers the change.
        $criteria = NostoCriteriaFactory::create('events_writer.find_existing_event')
            ->addFilter(new EqualsFilter('entityId', $id))
            ->addFilter(new EqualsFilter('productNumber', $productNumber))
            ->addFilter(new EqualsFilter('entityType', $name))
            ->addFilter(new EqualsFilter('claimedByJobId', null))
            ->setLimit(1);

        return $this->changelogRepository->searchIds($criteria, $context)->firstId() !== null;
    }
}
