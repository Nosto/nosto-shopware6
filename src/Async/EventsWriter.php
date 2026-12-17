<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Async;

use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Entity\Changelog\ChangelogEntity;
use Nosto\NostoIntegration\Utils\NostoCriteriaFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

class EventsWriter
{
    public const ORDER_ENTITY_PLACED_NAME = 'order_placed';

    public const ORDER_ENTITY_UPDATED_NAME = 'order_updated';

    public const NEWSLETTER_ENTITY_NAME = 'newsletter';

    public const PRODUCT_ENTITY_NAME = 'product';

    public const CATEGORY_ENTITY_NAME = 'category';

    public const DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME = 'dynamic_category_product_stream';

    public const CATEGORY_PRODUCT_ASSIGNMENT_ENTITY_NAME = 'category_product_assignment';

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

    /**
     * Same as writeEvent() for many products, with one lookup and one insert.
     *
     * @param array<string, string> $orderNumberMapping product id => product number
     */
    public function writeProductEvents(array $orderNumberMapping, Context $context): void
    {
        if ($orderNumberMapping === []) {
            return;
        }

        // As in writeEvent(): inside a transaction every change gets a row of its own, and otherwise
        // only an unclaimed row with the same product number covers the change.
        if (!$this->connection->isTransactionActive()) {
            $criteria = NostoCriteriaFactory::create('events_writer.find_existing_product_events')
                ->addFilter(new EqualsFilter('entityType', self::PRODUCT_ENTITY_NAME))
                ->addFilter(new EqualsAnyFilter('entityId', array_keys($orderNumberMapping)))
                ->addFilter(new EqualsFilter('claimedByJobId', null));

            /** @var ChangelogEntity $existing */
            foreach ($this->changelogRepository->search($criteria, $context)->getEntities() as $existing) {
                if (($orderNumberMapping[$existing->getEntityId()] ?? null) === $existing->getProductNumber()) {
                    unset($orderNumberMapping[$existing->getEntityId()]);
                }
            }

            if ($orderNumberMapping === []) {
                return;
            }
        }

        $rows = [];
        foreach ($orderNumberMapping as $productId => $productNumber) {
            $rows[] = [
                'entityType' => self::PRODUCT_ENTITY_NAME,
                'entityId' => $productId,
                'productNumber' => $productNumber,
            ];
        }

        $this->changelogRepository->create($rows, $context);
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
