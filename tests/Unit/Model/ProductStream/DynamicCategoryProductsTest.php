<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Model\ProductStream;

use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Model\ProductStream\DynamicCategoryProducts;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;

final class DynamicCategoryProductsTest extends TestCase
{
    public function testQueuesProductsThatJoinedOrLeftOneByOne(): void
    {
        $context = Context::createDefaultContext();
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->expects(self::never())->method('writeEvent');
        $eventsWriter->expects(self::once())
            ->method('writeProductEvents')
            ->with([
                'joined' => 'SW-JOINED',
                'left' => 'SW-LEFT',
            ], $context);

        $this->products($eventsWriter)->queueMembershipChange(
            'stream-id',
            ['kept', 'left'],
            ['kept', 'joined'],
            $context,
        );
    }

    public function testQueuesWholeGroupWhenManyProductsJoined(): void
    {
        $context = Context::createDefaultContext();
        $joined = array_map(static fn (int $i): string => 'joined-' . $i, range(1, 1001));
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->expects(self::once())
            ->method('writeEvent')
            ->with(EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME, 'stream-id', $context);
        $eventsWriter->expects(self::once())
            ->method('writeProductEvents')
            ->with([
                'left' => 'SW-LEFT',
            ], $context);

        $this->products($eventsWriter)->queueMembershipChange('stream-id', ['left'], $joined, $context);
    }

    public function testSkipsProductsThatLeftAndLogsWarningWhenManyLeft(): void
    {
        $context = Context::createDefaultContext();
        $left = array_map(static fn (int $i): string => 'left-' . $i, range(1, 1001));
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->expects(self::never())->method('writeEvent');
        $eventsWriter->expects(self::once())
            ->method('writeProductEvents')
            ->with([
                'joined' => 'SW-JOINED',
            ], $context);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(self::anything(), [
                'productStreamId' => 'stream-id',
                'productCount' => 1001,
            ]);

        $this->products($eventsWriter, $logger)->queueMembershipChange('stream-id', $left, ['joined'], $context);
    }

    public function testDoesNothingWhenGroupDidNotChange(): void
    {
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->expects(self::never())->method('writeEvent');
        $eventsWriter->expects(self::never())->method('writeProductEvents');

        $this->products($eventsWriter)->queueMembershipChange(
            'stream-id',
            ['kept'],
            ['kept'],
            Context::createDefaultContext(),
        );
    }

    private function products(EventsWriter $eventsWriter, ?LoggerInterface $logger = null): DynamicCategoryProducts
    {
        $productHelper = $this->createMock(ProductHelper::class);
        $productHelper->method('loadOrderNumberMapping')->willReturnCallback(
            static fn (array $ids): array => array_combine(
                $ids,
                array_map(static fn (string $id): string => 'SW-' . strtoupper($id), $ids),
            ),
        );

        return new DynamicCategoryProducts(
            $this->createMock(Connection::class),
            $productHelper,
            $eventsWriter,
            $logger ?? $this->createMock(LoggerInterface::class),
        );
    }
}
