<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\EventListener;

use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\EventListener\CategoryWrittenEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationCollection;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationEntity;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\ChangeSet;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Uuid\Uuid;

final class CategoryWrittenEventTest extends TestCase
{
    private Context $context;

    private string $categoryId;

    /**
     * @var list<array{string, string}>
     */
    private array $writtenEvents = [];

    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->categoryId = Uuid::randomHex();
        $this->writtenEvents = [];
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testWritesCategoryChangelogEvent(): void
    {
        $event = $this->createMock(EntityWrittenEvent::class);
        $event->method('getIds')->willReturn([$this->categoryId]);
        $event->method('getEntityName')->willReturn(CategoryDefinition::ENTITY_NAME);
        $event->method('getContext')->willReturn($this->context);

        $this->listener($this->createMock(EntityRepository::class))->onCategoryWritten($event);

        self::assertSame([[CategoryDefinition::ENTITY_NAME, $this->categoryId]], $this->writtenEvents);
    }

    public function testIgnoresUpdatesThatDoNotChangeProducts(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('search');
        $success = null;
        $event = $this->writeEvent([$this->updateCommand(['description', 'updated_at'])], [], $success);

        $this->listener($repository)->beforeCategoryWrite($event);

        self::assertNull($success);
        self::assertSame([], $this->writtenEvents);
    }

    public function testQueuesBothGroupsWhenGroupIsSwitched(): void
    {
        $previous = Uuid::randomHex();
        $current = Uuid::randomHex();

        $this->runWrite(
            [$this->updateCommand(['product_stream_id'])],
            [],
            [$this->dynamic($previous), $this->dynamic($current)],
        );

        self::assertSame([
            [EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $previous],
            [EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $current],
        ], $this->writtenEvents);
    }

    public function testLogsErrorInsteadOfFailingTheSaveWhenLoadingGroupsFails(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willThrowException(new RuntimeException('db down'));
        $this->logger->expects(self::once())->method('error');
        $success = null;
        $event = $this->writeEvent([$this->updateCommand(['product_stream_id'])], [], $success);

        $this->listener($repository)->beforeCategoryWrite($event);

        self::assertNull($success);
    }

    public function testLogsErrorInsteadOfFailingTheSaveWhenQueueingFails(): void
    {
        $this->logger->expects(self::once())->method('error');
        $success = null;
        $event = $this->writeEvent([$this->updateCommand(['parent_id'])], [], $success);
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->method('writeEvent')->willThrowException(new RuntimeException('db down'));
        $streamId = Uuid::randomHex();
        $listener = new CategoryWrittenEvent(
            $eventsWriter,
            $this->categoryRepository([
                $this->dynamic($streamId),
                $this->dynamic($streamId, parentId: Uuid::randomHex()),
            ], 2),
            $this->logger,
        );

        $listener->beforeCategoryWrite($event);
        self::assertNotNull($success);
        $success();
    }

    public function testQueuesWholeGroupForNewDynamicCategory(): void
    {
        $streamId = Uuid::randomHex();

        $this->runWrite([$this->command(InsertCommand::class, [])], [], [[], $this->dynamic($streamId)]);

        self::assertSame(
            [[EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $streamId]],
            $this->writtenEvents,
        );
    }

    public function testQueuesPreviousGroupWhenCategoryBecomesStatic(): void
    {
        $streamId = Uuid::randomHex();

        $this->runWrite(
            [$this->productAssignmentTypeChangeCommand()],
            [],
            [$this->dynamic($streamId), $this->dynamic($streamId, CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT)],
        );

        self::assertSame(
            [
                [EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $streamId],
                [EventsWriter::CATEGORY_PRODUCT_ASSIGNMENT_ENTITY_NAME, $this->categoryId],
            ],
            $this->writtenEvents,
        );
    }

    public function testDoesNotQueueCategoryAssignmentsWhenAssignmentTypeIsResubmittedUnchanged(): void
    {
        $command = $this->updateCommand(['product_assignment_type']);
        $command->method('getChangeSet')->willReturn(new ChangeSet(
            [
                'product_assignment_type' => 'value',
            ],
            [
                'product_assignment_type' => 'value',
            ],
            false,
        ));

        $streamId = Uuid::randomHex();
        $this->runWrite([$command], [], [$this->dynamic($streamId), $this->dynamic($streamId)]);

        self::assertSame([], $this->writtenEvents);
    }

    public function testRequestsChangeSetForProductAssignmentTypeUpdates(): void
    {
        $command = $this->updateCommand(['product_assignment_type']);
        $command->expects(self::once())->method('requestChangeSet');
        $event = $this->createMock(PreWriteValidationEvent::class);
        $event->method('getCommands')->willReturn([$command]);

        $this->listener($this->createMock(EntityRepository::class))->requestProductAssignmentChangeSets($event);
    }

    public function testQueuesWholeGroupOnceWhenCategoryIsRenamed(): void
    {
        $streamId = Uuid::randomHex();
        $translation = $this->command(
            UpdateCommand::class,
            ['name'],
            CategoryTranslationDefinition::ENTITY_NAME,
            [
                'category_id' => Uuid::fromHexToBytes($this->categoryId),
                'language_id' => Uuid::randomBytes(),
            ],
        );

        $this->runWrite([$this->updateCommand(['updated_at'])], [$translation], [
            $this->dynamic($streamId, name: 'Shoes'),
            $this->dynamic($streamId, name: 'Sneakers'),
        ]);

        self::assertSame(
            [[EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $streamId]],
            $this->writtenEvents,
        );
    }

    public function testQueuesWholeGroupWhenTranslationIsDeleted(): void
    {
        $streamId = Uuid::randomHex();
        $translation = $this->command(
            DeleteCommand::class,
            [],
            CategoryTranslationDefinition::ENTITY_NAME,
            [
                'category_id' => Uuid::fromHexToBytes($this->categoryId),
                'language_id' => Uuid::randomBytes(),
            ],
        );

        $this->runWrite([], [$translation], [
            $this->dynamic($streamId, name: 'Schuhe'),
            $this->dynamic($streamId, name: 'Shoes'),
        ]);

        self::assertSame(
            [[EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $streamId]],
            $this->writtenEvents,
        );
    }

    public function testQueuesWholeGroupWhenCategoryMoves(): void
    {
        $streamId = Uuid::randomHex();

        $this->runWrite([$this->updateCommand(['parent_id'])], [], [
            $this->dynamic($streamId),
            $this->dynamic($streamId, parentId: Uuid::randomHex()),
        ]);

        self::assertSame(
            [[EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $streamId]],
            $this->writtenEvents,
        );
    }

    public function testIgnoresResubmittedUnchangedValues(): void
    {
        $streamId = Uuid::randomHex();
        $translation = $this->command(
            UpdateCommand::class,
            ['name'],
            CategoryTranslationDefinition::ENTITY_NAME,
            [
                'category_id' => Uuid::fromHexToBytes($this->categoryId),
                'language_id' => Uuid::randomBytes(),
            ],
        );

        $this->runWrite(
            [$this->updateCommand(['description', 'parent_id', 'active', 'product_stream_id'])],
            [$translation],
            [$this->dynamic($streamId), $this->dynamic($streamId)],
        );

        self::assertSame([], $this->writtenEvents);
    }

    public function testQueuesBothGroupsWhenGroupIsSwitchedAndCategoryMoves(): void
    {
        $previous = Uuid::randomHex();
        $current = Uuid::randomHex();

        $this->runWrite(
            [$this->updateCommand(['product_stream_id', 'parent_id'])],
            [],
            [$this->dynamic($previous), $this->dynamic($current)],
        );

        self::assertSame([
            [EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $previous],
            [EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $current],
        ], $this->writtenEvents);
    }

    public function testWritesDescendantDynamicStreamsWhenCategoryMoves(): void
    {
        $descendantStreamId = Uuid::randomHex();
        $success = null;
        $event = $this->writeEvent([$this->updateCommand(['parent_id'])], [], $success);

        $searchIndex = 0;
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::exactly(4))->method('search')->willReturnCallback(
            function (Criteria $criteria, Context $callContext) use (
                &$searchIndex,
                $descendantStreamId,
            ): EntitySearchResult {
                self::assertSame($this->context, $callContext);
                $categories = new CategoryCollection();

                if ($criteria->getFilters() === []) {
                    self::assertSame([$this->categoryId], $criteria->getIds());
                } else {
                    $filter = $criteria->getFilters()[0] ?? null;
                    self::assertInstanceOf(ContainsFilter::class, $filter);
                    self::assertSame('path', $filter->getField());
                    self::assertSame('|' . $this->categoryId . '|', $filter->getValue());

                    $category = new CategoryEntity();
                    $category->setId(Uuid::randomHex());
                    $category->setProductStreamId($descendantStreamId);
                    $categories->add($category);
                }

                ++$searchIndex;

                return new EntitySearchResult(
                    CategoryDefinition::ENTITY_NAME,
                    $categories->count(),
                    $categories,
                    new AggregationResultCollection(),
                    $criteria,
                    $callContext,
                );
            },
        );
        $calls = [];
        $listener = new CategoryWrittenEvent($this->recordingEventsWriter($calls), $repository, $this->logger);

        $listener->beforeCategoryWrite($event);
        self::assertNotNull($success);
        $success();

        self::assertSame([
            [EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, $descendantStreamId, $this->context],
        ], $calls);
    }

    public function testWritesCategoryProductAssignmentEventWhenAssignmentTypeChanges(): void
    {
        $success = null;
        $event = $this->writeEvent([$this->productAssignmentTypeChangeCommand()], [], $success);

        $calls = [];
        $listener = new CategoryWrittenEvent(
            $this->recordingEventsWriter($calls),
            $this->categoryRepository([[], []]),
            $this->logger,
        );

        $listener->beforeCategoryWrite($event);
        self::assertNotNull($success);
        $success();

        self::assertSame([
            [EventsWriter::CATEGORY_PRODUCT_ASSIGNMENT_ENTITY_NAME, $this->categoryId, $this->context],
        ], $calls);
    }

    /**
     * @param list<WriteCommand> $categoryCommands
     * @param list<WriteCommand> $translationCommands
     * @param list<array<string, array{string, string, string|null, string}>> $categoriesBySearch
     */
    private function runWrite(
        array $categoryCommands,
        array $translationCommands,
        array $categoriesBySearch,
    ): void {
        $success = null;
        $event = $this->writeEvent($categoryCommands, $translationCommands, $success);

        $this->listener($this->categoryRepository(
            $categoriesBySearch,
            $this->countDescendantSearches($categoryCommands),
        ))->beforeCategoryWrite($event);

        self::assertSame([], $this->writtenEvents, 'Nothing may be queued before the write succeeds.');
        self::assertNotNull($success);
        $success();
    }

    /**
     * @return array<string, array{string, string, string|null, string}>
     */
    private function dynamic(
        string $streamId,
        string $assignmentType = CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT_STREAM,
        ?string $parentId = null,
        string $name = 'Shoes',
    ): array {
        return [
            $this->categoryId => [$streamId, $assignmentType, $parentId, $name],
        ];
    }

    private function listener(EntityRepository $repository): CategoryWrittenEvent
    {
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->method('writeEvent')->willReturnCallback(
            function (string $entityName, string $entityId): void {
                $this->writtenEvents[] = [$entityName, $entityId];
            },
        );

        return new CategoryWrittenEvent($eventsWriter, $repository, $this->logger);
    }

    /**
     * @param list<string> $fields
     */
    private function updateCommand(array $fields): WriteCommand
    {
        return $this->command(UpdateCommand::class, $fields);
    }

    /**
     * Mocks only the write command methods every supported Shopware version has.
     *
     * @param class-string<WriteCommand> $class
     * @param list<string> $fields storage names in the payload
     * @param array<string, string>|null $primaryKey storage name => bytes
     */
    private function command(
        string $class,
        array $fields,
        string $entityName = CategoryDefinition::ENTITY_NAME,
        ?array $primaryKey = null,
    ): WriteCommand {
        $command = $this->createMock($class);
        $command->method('getEntityName')->willReturn($entityName);
        $command->method('getPrimaryKey')->willReturn($primaryKey ?? [
            'id' => Uuid::fromHexToBytes($this->categoryId),
            'version_id' => Uuid::randomBytes(),
        ]);
        $command->method('getPayload')->willReturn(array_fill_keys($fields, 'value'));
        return $command;
    }

    private function productAssignmentTypeChangeCommand(): WriteCommand
    {
        $command = $this->updateCommand(['product_assignment_type']);
        $command->method('getChangeSet')->willReturn(new ChangeSet(
            [
                'product_assignment_type' => 'old-value',
            ],
            [
                'product_assignment_type' => 'value',
            ],
            false,
        ));

        return $command;
    }

    /**
     * @param list<WriteCommand> $categoryCommands
     * @param list<WriteCommand> $translationCommands
     * @param callable(): void|null $success
     */
    private function writeEvent(
        array $categoryCommands,
        array $translationCommands,
        ?callable &$success,
    ): EntityWriteEvent {
        $event = $this->createMock(EntityWriteEvent::class);
        $event->method('getCommands')->willReturn([...$categoryCommands, ...$translationCommands]);
        $event->method('getContext')->willReturn($this->context);
        $event->method('addSuccess')->willReturnCallback(static function (callable $callback) use (&$success): void {
            $success = $callback;
        });

        return $event;
    }

    /**
     * @param list<array<string, array{string, string, string|null, string}>> $categoriesBySearch
     */
    private function categoryRepository(array $categoriesBySearch, int $descendantSearches = 0): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $searchIndex = 0;
        $repository->expects(self::exactly(count($categoriesBySearch) + $descendantSearches))
            ->method('search')
            ->willReturnCallback(function (Criteria $criteria, Context $context) use (
                &$searchIndex,
                $categoriesBySearch,
            ): EntitySearchResult {
                $categories = new CategoryCollection();
                if ($criteria->getFilters() !== []) {
                    return new EntitySearchResult(
                        CategoryDefinition::ENTITY_NAME,
                        0,
                        $categories,
                        new AggregationResultCollection(),
                        $criteria,
                        $context,
                    );
                }

                self::assertSame([$this->categoryId], $criteria->getIds());
                self::assertTrue($criteria->hasAssociation('translations'));
                foreach ($categoriesBySearch[$searchIndex++] as $id => [$streamId, $assignmentType, $parentId, $name]) {
                    $translation = new CategoryTranslationEntity();
                    $translation->setUniqueIdentifier(Uuid::randomHex());
                    $translation->setLanguageId(Defaults::LANGUAGE_SYSTEM);
                    $translation->setName($name);

                    $category = new CategoryEntity();
                    $category->setId($id);
                    $category->setProductStreamId($streamId);
                    $category->setProductAssignmentType($assignmentType);
                    $category->setParentId($parentId);
                    $category->setActive(true);
                    $category->setTranslations(new CategoryTranslationCollection([$translation]));
                    $categories->add($category);
                }

                return new EntitySearchResult(
                    CategoryDefinition::ENTITY_NAME,
                    $categories->count(),
                    $categories,
                    new AggregationResultCollection(),
                    $criteria,
                    $context,
                );
            });

        return $repository;
    }

    /**
     * @param list<WriteCommand> $categoryCommands
     */
    private function countDescendantSearches(array $categoryCommands): int
    {
        $movedCategories = 0;
        foreach ($categoryCommands as $command) {
            if (array_key_exists('parent_id', $command->getPayload())) {
                ++$movedCategories;
            }
        }

        return $movedCategories * 2;
    }

    /**
     * @param list<array{string, string, Context}> $calls
     */
    private function recordingEventsWriter(array &$calls): EventsWriter
    {
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->method('writeEvent')->willReturnCallback(
            static function (string $entityName, string $entityId, Context $context) use (&$calls): void {
                $calls[] = [$entityName, $entityId, $context];
            },
        );

        return $eventsWriter;
    }
}
