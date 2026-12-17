<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Async;

use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Async\EventsWriter;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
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
            ->willReturnCallback(static function (Criteria $criteria) use ($searchResult): IdSearchResult {
                // A claimed row is already handed to a sync, so only unclaimed rows cover the change.
                $claimFilters = array_values(array_filter(
                    $criteria->getFilters(),
                    static fn ($filter): bool => $filter instanceof EqualsFilter
                        && $filter->getField() === 'claimedByJobId',
                ));
                self::assertCount(1, $claimFilters);
                self::assertNull($claimFilters[0]->getValue());

                return $searchResult;
            });
        $repository->expects($this->once())
            ->method('create')
            ->with([
                [
                    'entityType' => EventsWriter::PRODUCT_ENTITY_NAME,
                    'entityId' => 'product-id',
                    'productNumber' => 'product-number',
                ],
            ]);

        $writer = new EventsWriter($repository, $this->connection(false));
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

        $writer = new EventsWriter($repository, $this->connection(false));
        $writer->writeEvent(
            EventsWriter::PRODUCT_ENTITY_NAME,
            'product-id',
            Context::createDefaultContext(),
            'product-number',
        );
    }

    /**
     * Inside an outer transaction the change is not visible to a sync yet. A pending row could be
     * claimed and synced with older data before the change commits, so a row is always written; it
     * commits together with the change.
     */
    public function testWriteEventAlwaysCreatesARowInsideATransaction(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('searchIds');
        $repository->expects($this->once())
            ->method('create')
            ->with([
                [
                    'entityType' => EventsWriter::PRODUCT_ENTITY_NAME,
                    'entityId' => 'product-id',
                    'productNumber' => 'product-number',
                ],
            ]);

        $writer = new EventsWriter($repository, $this->connection(true));
        $writer->writeEvent(
            EventsWriter::PRODUCT_ENTITY_NAME,
            'product-id',
            Context::createDefaultContext(),
            'product-number',
        );
    }

    private function connection(bool $inTransaction): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn($inTransaction);

        return $connection;
    }
}
