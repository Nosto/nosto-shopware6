<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\EventListener;

use Nosto\NostoIntegration\Async\EventsWriter;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Category\CategoryEvents;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class CategoryWrittenEvent implements EventSubscriberInterface
{
    public function __construct(
        private readonly EventsWriter $eventsWriter,
        private readonly EntityRepository $categoryRepository,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            CategoryEvents::CATEGORY_WRITTEN_EVENT => 'onCategoryWritten',
            EntityWriteEvent::class => 'beforeCategoryWrite',
        ];
    }

    public function onCategoryWritten(EntityWrittenEvent $event): void
    {
        $this->writeEvents($event->getIds(), $event->getEntityName(), $event->getContext());
    }

    public function beforeCategoryWrite(EntityWriteEvent $event): void
    {
        $categoryIds = array_values(array_filter(
            $event->getIds(CategoryDefinition::ENTITY_NAME),
            static fn (mixed $id): bool => is_string($id),
        ));
        if ($categoryIds === []) {
            return;
        }

        $context = $event->getContext();
        $previousProductStreamIds = $this->loadProductStreamIds($categoryIds, $context);
        $movedCategoryIds = $this->getMovedCategoryIds($event);
        $changedProductAssignmentCategoryIds = $this->getProductAssignmentChangedCategoryIds($event);
        $previousProductStreamIds = [
            ...$previousProductStreamIds,
            ...$this->loadDescendantProductStreamIds($movedCategoryIds, $context),
        ];

        $event->addSuccess(function () use (
            $categoryIds,
            $context,
            $movedCategoryIds,
            $previousProductStreamIds,
            $changedProductAssignmentCategoryIds,
        ): void {
            $currentProductStreamIds = $this->loadProductStreamIds($categoryIds, $context);
            $currentProductStreamIds = [
                ...$currentProductStreamIds,
                ...$this->loadDescendantProductStreamIds($movedCategoryIds, $context),
            ];

            $this->writeEvents(
                array_values(array_unique([...$previousProductStreamIds, ...$currentProductStreamIds])),
                EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                $context,
            );
            $this->writeEvents(
                $changedProductAssignmentCategoryIds,
                EventsWriter::CATEGORY_PRODUCT_ASSIGNMENT_ENTITY_NAME,
                $context,
            );
        });
    }

    /**
     * @param list<string> $categoryIds
     * @return list<string>
     */
    private function loadProductStreamIds(array $categoryIds, Context $context): array
    {
        $categories = $this->categoryRepository->search(new Criteria($categoryIds), $context);
        $productStreamIds = [];
        /** @var CategoryEntity $category */
        foreach ($categories as $category) {
            $productStreamId = $category->getProductStreamId();
            if ($productStreamId !== null) {
                $productStreamIds[$productStreamId] = true;
            }
        }

        return array_keys($productStreamIds);
    }

    /**
     * Shopware updates the paths of child categories directly in the tree updater. Those updates
     * do not emit category write events, so collect their dynamic product streams around a move.
     *
     * @param list<string> $categoryIds
     * @return list<string>
     */
    private function loadDescendantProductStreamIds(array $categoryIds, Context $context): array
    {
        $productStreamIds = [];
        foreach ($categoryIds as $categoryId) {
            $criteria = new Criteria();
            $criteria->addFilter(new ContainsFilter('path', '|' . $categoryId . '|'));

            /** @var CategoryEntity $category */
            foreach ($this->categoryRepository->search($criteria, $context) as $category) {
                $productStreamId = $category->getProductStreamId();
                if ($productStreamId !== null) {
                    $productStreamIds[$productStreamId] = true;
                }
            }
        }

        return array_keys($productStreamIds);
    }

    /**
     * @return list<string>
     */
    private function getMovedCategoryIds(EntityWriteEvent $event): array
    {
        return $this->getCategoryIdsWithChangedField($event, 'parent_id');
    }

    /**
     * @return list<string>
     */
    private function getProductAssignmentChangedCategoryIds(EntityWriteEvent $event): array
    {
        return $this->getCategoryIdsWithChangedField($event, 'product_assignment_type');
    }

    /**
     * @return list<string>
     */
    private function getCategoryIdsWithChangedField(EntityWriteEvent $event, string $field): array
    {
        $categoryIds = [];
        /** @var WriteCommand $command */
        foreach ($event->getCommandsForEntity(CategoryDefinition::ENTITY_NAME) as $command) {
            if (!$command->hasField($field)) {
                continue;
            }

            $categoryId = $command->getPrimaryKey()['id'] ?? null;
            if (is_string($categoryId)) {
                $categoryIds[strlen($categoryId) === 16 ? Uuid::fromBytesToHex($categoryId) : $categoryId] = true;
            }
        }

        return array_keys($categoryIds);
    }

    private function writeEvents(array $ids, string $entityName, Context $context): void
    {
        foreach ($ids as $categoryId) {
            $this->eventsWriter->writeEvent(
                $entityName,
                $categoryId,
                $context,
            );
        }
    }
}
