<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Async;

use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\Entity\Changelog\ChangelogEntity;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;

final class EventsWriterTest extends TestCase
{
    public function testWriteEventCreatesChangelogEntryWhenItDoesNotExistYet(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $searchResult = new IdSearchResult(
            0,
            [],
            new Criteria(),
            Context::createDefaultContext(),
        );

        $repository->expects($this->once())
            ->method('searchIds')
            ->willReturn($searchResult);
        $repository->expects($this->once())
            ->method('create')
            ->with([
                [
                    'entityType' => EventsWriter::PRODUCT_ENTITY_NAME,
                    'entityId' => 'product-id',
                    'productNumber' => 'product-number',
                ],
            ]);

        $writer = new EventsWriter($repository);
        $writer->writeEvent(
            EventsWriter::PRODUCT_ENTITY_NAME,
            'product-id',
            Context::createDefaultContext(),
            'product-number',
        );
    }

    public function testWriteEventSkipsDuplicateChangelogEntries(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $searchResult = new IdSearchResult(
            1,
            [
                [
                    'primaryKey' => 'existing-id',
                    'data' => [],
                ],
            ],
            new Criteria(),
            Context::createDefaultContext(),
        );

        $repository->expects($this->once())
            ->method('searchIds')
            ->willReturn($searchResult);
        $repository->expects($this->never())
            ->method('create');

        $writer = new EventsWriter($repository);
        $writer->writeEvent(
            EventsWriter::PRODUCT_ENTITY_NAME,
            'product-id',
            Context::createDefaultContext(),
            'product-number',
        );
    }

    public function testWriteProductEventsCreatesOnlyMissingEventsInOneInsert(): void
    {
        $context = Context::createDefaultContext();
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())
            ->method('search')
            ->willReturn(new EntitySearchResult(
                'nosto_integration_entity_changelog',
                2,
                new EntityCollection([
                    $this->changelogRow('row-1', 'product-1', 'SW-1'),
                    $this->changelogRow('row-2', 'product-2', 'SW-OLD'),
                ]),
                null,
                new Criteria(),
                $context,
            ));
        $repository->expects($this->once())
            ->method('create')
            ->with([
                [
                    'entityType' => EventsWriter::PRODUCT_ENTITY_NAME,
                    'entityId' => 'product-2',
                    'productNumber' => 'SW-2',
                ],
                [
                    'entityType' => EventsWriter::PRODUCT_ENTITY_NAME,
                    'entityId' => 'product-3',
                    'productNumber' => 'SW-3',
                ],
            ], $context);

        (new EventsWriter($repository))->writeProductEvents([
            'product-1' => 'SW-1',
            'product-2' => 'SW-2',
            'product-3' => 'SW-3',
        ], $context);
    }

    public function testWriteProductEventsDoesNothingForEmptyInput(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('search');
        $repository->expects($this->never())->method('create');

        (new EventsWriter($repository))->writeProductEvents([], Context::createDefaultContext());
    }

    private function changelogRow(string $id, string $entityId, string $productNumber): ChangelogEntity
    {
        $row = new ChangelogEntity();
        $row->setId($id);
        $row->setEntityId($entityId);
        $row->setProductNumber($productNumber);

        return $row;
    }
}
