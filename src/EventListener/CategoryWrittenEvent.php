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
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

class CategoryWrittenEvent implements EventSubscriberInterface
{
    /**
     * Category fields that decide which dynamic product group the category shows.
     */
    private const STREAM_FIELDS = ['product_stream_id', 'product_assignment_type'];

    /**
     * Category fields that change how the category appears on its products (path or visibility).
     */
    private const LABEL_FIELDS = ['parent_id', 'active'];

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
     * Errors are logged and never fail the merchant's category save.
     */
    public function beforeCategoryWrite(EntityWriteEvent $event): void
    {
        try {
            $changes = $this->getRelevantChanges($event);
            if ($changes === []) {
                return;
            }

            $context = $event->getContext();
            $categoryIds = array_keys($changes);
            $previousStreamIds = $this->loadStreamIds($categoryIds, $context);
        } catch (Throwable $e) {
            $this->logException($e);

            return;
        }

        $event->addSuccess(function () use ($changes, $categoryIds, $context, $previousStreamIds): void {
            try {
                $this->writeEvents(
                    $this->getChangedStreamIds(
                        $changes,
                        $previousStreamIds,
                        $this->loadStreamIds($categoryIds, $context),
                    ),
                    EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                    $context,
                );
            } catch (Throwable $e) {
                $this->logException($e);
            }
        });
    }

    /**
     * @param array<string, bool> $changes category id => whether name, parent or active flag changed
     * @param array<string, string> $previousStreamIds
     * @param array<string, string> $currentStreamIds
     * @return list<string>
     */
    private function getChangedStreamIds(array $changes, array $previousStreamIds, array $currentStreamIds): array
    {
        $streamIds = [];
        foreach ($changes as $categoryId => $labelChanged) {
            $previous = $previousStreamIds[$categoryId] ?? null;
            $current = $currentStreamIds[$categoryId] ?? null;
            if ($previous === $current && !$labelChanged) {
                continue;
            }

            foreach ([$previous, $current] as $streamId) {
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
     * Uses only write command methods that every supported Shopware version has.
     *
     * @return array<string, bool> category id => whether name, parent or active flag changed
     */
    private function getRelevantChanges(EntityWriteEvent $event): array
    {
        $changes = [];
        $translationCommands = [];
        foreach ($event->getCommands() as $command) {
            if ($command->getEntityName() === CategoryTranslationDefinition::ENTITY_NAME) {
                $translationCommands[] = $command;
                continue;
            }

            if ($command->getEntityName() !== CategoryDefinition::ENTITY_NAME) {
                continue;
            }

            $categoryId = $this->getPrimaryKeyValue($command, 'id');
            if ($categoryId === null) {
                continue;
            }

            // Inserts and deletes always change the category's products.
            if (!$command instanceof UpdateCommand) {
                $changes[$categoryId] = true;
                continue;
            }

            if ($this->hasAnyField($command, self::LABEL_FIELDS)) {
                $changes[$categoryId] = true;
            } elseif ($this->hasAnyField($command, self::STREAM_FIELDS)) {
                $changes[$categoryId] ??= false;
            }
        }

        foreach ($translationCommands as $command) {
            $categoryId = $this->getPrimaryKeyValue($command, 'category_id');
            if ($categoryId !== null && $this->hasAnyField($command, ['name'])) {
                $changes[$categoryId] = true;
            }
        }

        return $changes;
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
     * @return array<string, string> category id => dynamic product group id, for dynamic categories only
     */
    private function loadStreamIds(array $categoryIds, Context $context): array
    {
        $categories = $this->categoryRepository->search(new Criteria($categoryIds), $context);
        $streamIds = [];
        /** @var CategoryEntity $category */
        foreach ($categories as $category) {
            $streamId = $category->getProductStreamId();
            if ($streamId !== null
                && $category->getProductAssignmentType() === CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT_STREAM
            ) {
                $streamIds[$category->getId()] = $streamId;
            }
        }

        return $streamIds;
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
