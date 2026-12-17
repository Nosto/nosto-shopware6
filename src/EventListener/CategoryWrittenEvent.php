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
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

class CategoryWrittenEvent implements EventSubscriberInterface
{
    private const FIELDS = ['product_stream_id', 'product_assignment_type', 'parent_id', 'active'];

    public function __construct(
        private readonly EventsWriter $eventsWriter,
        private readonly EntityRepository $categoryRepository,
        private readonly ?LoggerInterface $logger = null,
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
        try {
            $categoryIds = $this->getCandidateCategoryIds($event);
            if ($categoryIds === []) {
                return;
            }

            $context = $event->getContext();
            $previous = $this->loadSnapshots($categoryIds, $context);
            $movedCandidateIds = $this->getCategoryIdsWithSubmittedField($event, 'parent_id');
            $previousDescendantStreamIds = $this->loadDescendantProductStreamIds($movedCandidateIds, $context);
        } catch (Throwable $e) {
            $this->logException($e);

            return;
        }

        $event->addSuccess(function () use ($categoryIds, $context, $previous, $previousDescendantStreamIds): void {
            try {
                $current = $this->loadSnapshots($categoryIds, $context);
                $movedCategoryIds = $this->getIdsWithChangedValue($categoryIds, $previous, $current, 'parentId');
                $changedProductAssignmentCategoryIds = $this->getIdsWithChangedValue(
                    $categoryIds,
                    $previous,
                    $current,
                    'assignmentType',
                );
                $descendantStreamIds = [];
                foreach ($movedCategoryIds as $categoryId) {
                    $descendantStreamIds = [
                        ...$descendantStreamIds,
                        ...($previousDescendantStreamIds[$categoryId] ?? []),
                    ];
                }
                if ($movedCategoryIds !== []) {
                    $descendantStreamIds = [
                        ...$descendantStreamIds,
                        ...array_merge(
                            ...array_values($this->loadDescendantProductStreamIds($movedCategoryIds, $context)),
                        ),
                    ];
                }

                $this->writeEvents(
                    array_values(array_unique([
                        ...$this->getChangedStreamIds($categoryIds, $previous, $current),
                        ...$descendantStreamIds,
                    ])),
                    EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                    $context,
                );
                $this->writeEvents(
                    $changedProductAssignmentCategoryIds,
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
     * @param array<string, array{streamId: string|null, label: string, parentId: string|null, assignmentType: string|null}> $previous
     * @param array<string, array{streamId: string|null, label: string, parentId: string|null, assignmentType: string|null}> $current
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

    /**
     * @param list<string> $categoryIds
     * @param array<string, array{streamId: string|null, label: string, parentId: string|null, assignmentType: string|null}> $previous
     * @param array<string, array{streamId: string|null, label: string, parentId: string|null, assignmentType: string|null}> $current
     * @return list<string>
     */
    private function getIdsWithChangedValue(array $categoryIds, array $previous, array $current, string $field): array
    {
        return array_values(array_filter(
            $categoryIds,
            static fn (string $categoryId): bool => ($previous[$categoryId][$field] ?? null) !== ($current[$categoryId][$field] ?? null),
        ));
    }

    private function logException(Throwable $e): void
    {
        $this->logger?->error(
            'Nosto: could not queue products of a changed dynamic category.',
            [
                'error' => $e->getMessage(),
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function getCandidateCategoryIds(EntityWriteEvent $event): array
    {
        $categoryIds = [];
        foreach ($event->getCommands() as $command) {
            if ($command->getEntityName() === CategoryTranslationDefinition::ENTITY_NAME) {
                $categoryId = $this->getPrimaryKeyValue($command, 'category_id');
                if ($categoryId !== null && (!$command instanceof UpdateCommand || $this->hasAnyField(
                    $command,
                    ['name'],
                ))) {
                    $categoryIds[$categoryId] = true;
                }

                continue;
            }

            if ($command->getEntityName() !== CategoryDefinition::ENTITY_NAME) {
                continue;
            }

            $categoryId = $this->getPrimaryKeyValue($command, 'id');
            if ($categoryId !== null && (!$command instanceof UpdateCommand || $this->hasAnyField(
                $command,
                self::FIELDS,
            ))) {
                $categoryIds[$categoryId] = true;
            }
        }

        return array_keys($categoryIds);
    }

    /**
     * @param list<string> $fields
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
     * @return list<string>
     */
    private function getCategoryIdsWithSubmittedField(EntityWriteEvent $event, string $field): array
    {
        $categoryIds = [];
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

    /**
     * @param list<string> $categoryIds
     * @return array<string, array{streamId: string|null, label: string, parentId: string|null, assignmentType: string|null}>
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

            $assignmentType = $category->getProductAssignmentType();
            $snapshots[$category->getId()] = [
                'streamId' => $assignmentType === CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT_STREAM
                    ? $category->getProductStreamId()
                    : null,
                'label' => (string) json_encode([$category->getParentId(), $category->getActive(), $names]),
                'parentId' => $category->getParentId(),
                'assignmentType' => $assignmentType,
            ];
        }

        return $snapshots;
    }

    /**
     * @param list<string> $categoryIds
     * @return array<string, list<string>>
     */
    private function loadDescendantProductStreamIds(array $categoryIds, Context $context): array
    {
        $streamIdsByCategory = [];
        foreach ($categoryIds as $categoryId) {
            $criteria = new Criteria();
            $criteria->addFilter(new ContainsFilter('path', '|' . $categoryId . '|'));
            $streamIds = [];
            /** @var CategoryEntity $category */
            foreach ($this->categoryRepository->search($criteria, $context) as $category) {
                $productStreamId = $category->getProductStreamId();
                if ($productStreamId !== null) {
                    $streamIds[$productStreamId] = true;
                }
            }
            $streamIdsByCategory[$categoryId] = array_keys($streamIds);
        }

        return $streamIdsByCategory;
    }

    /**
     * @param list<string> $ids
     */
    private function writeEvents(array $ids, string $entityName, Context $context): void
    {
        foreach ($ids as $id) {
            $this->eventsWriter->writeEvent($entityName, $id, $context);
        }
    }
}
