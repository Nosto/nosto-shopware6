<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\EventListener;

use Nosto\NostoIntegration\Async\EventsWriter;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Category\CategoryEvents;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

class CategoryWrittenEvent implements EventSubscriberInterface
{
    /**
     * Category fields that decide which dynamic product group the category shows (group and assignment
     * type) or how the category appears on its products (path and visibility).
     */
    private const FIELDS = ['product_stream_id', 'product_assignment_type', 'parent_id', 'active'];

    public function __construct(
        private readonly EventsWriter $eventsWriter,
        private readonly EntityRepository $categoryRepository,
        private readonly LoggerInterface $logger,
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
            PreWriteValidationEvent::class => 'requestProductAssignmentChangeSets',
        ];
    }

    public function onCategoryWritten(EntityWrittenEvent $event): void
    {
        $this->writeEvents($event->getIds(), $event->getEntityName(), $event->getContext());
    }

    /**
     * Queues the dynamic product groups whose products change with this category write:
     * - group unchanged: nothing, unless the category's name, parent or active flag changed;
     * - group switched, added or removed: the previous and the current group.
     *
     * Values are compared before and after the write, so resubmitted unchanged values queue nothing.
     * Errors are logged and never fail the merchant's category save.
     */
    public function beforeCategoryWrite(EntityWriteEvent $event): void
    {
        try {
            $categoryIds = $this->getCandidateCategoryIds($event);
            if ($categoryIds === []) {
                return;
            }

            $context = $event->getContext();
            $previous = $this->loadSnapshots($categoryIds, $context);
            $movedCategoryIds = $this->getMovedCategoryIds($event);
            $previousDescendantStreamIds = $this->loadDescendantProductStreamIds($movedCategoryIds, $context);
        } catch (Throwable $e) {
            $this->logException($e);

            return;
        }

        $event->addSuccess(function () use (
            $event,
            $categoryIds,
            $context,
            $previous,
            $movedCategoryIds,
            $previousDescendantStreamIds,
        ): void {
            try {
                $currentDescendantStreamIds = $this->loadDescendantProductStreamIds($movedCategoryIds, $context);
                $this->writeEvents(
                    array_values(array_unique([
                        ...$this->getChangedStreamIds(
                            $categoryIds,
                            $previous,
                            $this->loadSnapshots($categoryIds, $context),
                        ),
                        ...$previousDescendantStreamIds,
                        ...$currentDescendantStreamIds,
                    ])),
                    EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                    $context,
                );
                $this->writeEvents(
                    $this->getProductAssignmentChangedCategoryIds($event),
                    EventsWriter::CATEGORY_PRODUCT_ASSIGNMENT_ENTITY_NAME,
                    $context,
                );
            } catch (Throwable $e) {
                $this->logException($e);
            }
        });
    }

    /**
     * @param list<string> $categoryIds
     * @param array<string, array{streamId: string|null, label: string}> $previous
     * @param array<string, array{streamId: string|null, label: string}> $current
     * @return list<string>
     */
    private function getChangedStreamIds(array $categoryIds, array $previous, array $current): array
    {
        $streamIds = [];
        foreach ($categoryIds as $categoryId) {
            $previousStreamId = $previous[$categoryId]['streamId'] ?? null;
            $currentStreamId = $current[$categoryId]['streamId'] ?? null;
            $labelChanged = ($previous[$categoryId]['label'] ?? null) !== ($current[$categoryId]['label'] ?? null);
            if ($previousStreamId === $currentStreamId && !$labelChanged) {
                continue;
            }

            foreach ([$previousStreamId, $currentStreamId] as $streamId) {
                if ($streamId !== null) {
                    $streamIds[$streamId] = true;
                }
            }
        }

        return array_keys($streamIds);
    }

    private function logException(Throwable $e): void
    {
        $this->logger->error(
            'Nosto: could not queue products of a changed dynamic category.',
            [
                'error' => $e->getMessage(),
            ],
        );
    }

    /**
     * Categories whose write submits a field that can change their dynamic products.
     * Uses only write command methods that every supported Shopware version has.
     *
     * @return list<string>
     */
    private function getCandidateCategoryIds(EntityWriteEvent $event): array
    {
        $categoryIds = [];
        foreach ($event->getCommands() as $command) {
            if ($command->getEntityName() === CategoryTranslationDefinition::ENTITY_NAME) {
                $categoryId = $this->getPrimaryKeyValue($command, 'category_id');
                // Inserting or deleting a translation changes the name shown in that language.
                if ($categoryId !== null
                    && (!$command instanceof UpdateCommand || $this->hasAnyField($command, ['name']))
                ) {
                    $categoryIds[$categoryId] = true;
                }

                continue;
            }

            if ($command->getEntityName() !== CategoryDefinition::ENTITY_NAME) {
                continue;
            }

            $categoryId = $this->getPrimaryKeyValue($command, 'id');
            // Inserts and deletes always change the category's products.
            if ($categoryId !== null
                && (!$command instanceof UpdateCommand || $this->hasAnyField($command, self::FIELDS))
            ) {
                $categoryIds[$categoryId] = true;
            }
        }

        return array_keys($categoryIds);
    }

    /**
     * @param list<string> $fields storage names
     */
    private function hasAnyField(WriteCommand $command, array $fields): bool
    {
        return array_intersect_key($command->getPayload(), array_flip($fields)) !== [];
    }

    private function getPrimaryKeyValue(WriteCommand $command, string $storageName): ?string
    {
        $value = $command->getPrimaryKey()[$storageName] ?? null;

        return is_string($value) && strlen($value) === 16 ? Uuid::fromBytesToHex($value) : null;
    }

    /**
     * @param list<string> $categoryIds
     * @return array<string, array{streamId: string|null, label: string}> category id => dynamic product
     *     group id (null for non-dynamic categories) and the name, parent and active flag it is sent with
     */
    private function loadSnapshots(array $categoryIds, Context $context): array
    {
        $criteria = new Criteria($categoryIds);
        $criteria->addAssociation('translations');
        $snapshots = [];
        /** @var CategoryEntity $category */
        foreach ($this->categoryRepository->search($criteria, $context) as $category) {
            $names = [];
            foreach ($category->getTranslations() ?? [] as $translation) {
                $names[$translation->getLanguageId()] = $translation->getName();
            }
            ksort($names);

            $isDynamic = $category->getProductAssignmentType()
                === CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT_STREAM;
            $snapshots[$category->getId()] = [
                'streamId' => $isDynamic ? $category->getProductStreamId() : null,
                'label' => (string) json_encode([$category->getParentId(), $category->getActive(), $names]),
            ];
        }

        return $snapshots;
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
        $categoryIds = [];
        foreach ($event->getCommands() as $command) {
            if ($command->getEntityName() !== CategoryDefinition::ENTITY_NAME
                || !$this->hasAnyField($command, ['product_assignment_type'])
                || ($command instanceof UpdateCommand && !$command->getChangeSet()?->hasChanged(
                    'product_assignment_type',
                ))
            ) {
                continue;
            }

            $categoryId = $this->getPrimaryKeyValue($command, 'id');
            if ($categoryId !== null) {
                $categoryIds[$categoryId] = true;
            }
        }

        return array_keys($categoryIds);
    }

    /**
     * @return list<string>
     */
    private function getCategoryIdsWithChangedField(EntityWriteEvent $event, string $field): array
    {
        $categoryIds = [];
        /** @var WriteCommand $command */
        foreach ($event->getCommands() as $command) {
            if ($command->getEntityName() !== CategoryDefinition::ENTITY_NAME
                || !$this->hasAnyField($command, [$field])
            ) {
                continue;
            }

            $categoryId = $this->getPrimaryKeyValue($command, 'id');
            if ($categoryId !== null) {
                $categoryIds[$categoryId] = true;
            }
        }

        return array_keys($categoryIds);
    }

    public function requestProductAssignmentChangeSets(PreWriteValidationEvent $event): void
    {
        foreach ($event->getCommands() as $command) {
            if ($command instanceof UpdateCommand
                && $command->getEntityName() === CategoryDefinition::ENTITY_NAME
                && $this->hasAnyField($command, ['product_assignment_type'])) {
                $command->requestChangeSet();
            }
        }
    }

    private function writeEvents(array $ids, string $entityName, Context $context): void
    {
        foreach ($ids as $id) {
            $this->eventsWriter->writeEvent(
                $entityName,
                $id,
                $context,
            );
        }
    }
}
