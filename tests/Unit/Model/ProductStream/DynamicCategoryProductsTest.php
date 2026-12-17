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

    /**
     * A sync rebuilds a variant's parent with all of its variants, so variants that joined or left are
     * queued as their parent, once.
     */
    public function testQueuesTheParentOnceForVariantsThatJoinedOrLeft(): void
    {
        $context = Context::createDefaultContext();
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->expects(self::once())
            ->method('writeProductEvents')
            ->with([
                'parent' => 'SW-PARENT',
                'standalone' => 'SW-STANDALONE',
            ], $context);

        $this->products($eventsWriter)->queueMembershipChange(
            'stream-id',
            ['variant-parent-2'],
            ['variant-parent-1', 'standalone'],
            $context,
        );
    }

    /**
     * Chunks are mapped one by one, so a parent with variants in several chunks is queued only in the
     * first of them.
     */
    public function testQueuesAParentOnlyOnceAcrossChunks(): void
    {
        $context = Context::createDefaultContext();
        $joined = array_map(static fn (int $i): string => 'variant-parent-' . $i, range(1, 501));
        $written = [];
        $eventsWriter = $this->createMock(EventsWriter::class);
        $eventsWriter->expects(self::exactly(2))
            ->method('writeProductEvents')
            ->willReturnCallback(static function (array $mapping) use (&$written): void {
                $written[] = $mapping;
            });

        $this->products($eventsWriter)->queueMembershipChange('stream-id', [], $joined, $context);

        self::assertSame([[
            'parent' => 'SW-PARENT',
        ], []], $written);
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
        // Variants, named "variant-<parent>-<n>", map to their parent; other ids are their own parent.
        $productHelper = $this->createMock(ProductHelper::class);
        $productHelper->method('loadParentOrderNumberMapping')->willReturnCallback(
            static function (array $ids): array {
                $mapping = [];
                foreach ($ids as $id) {
                    $parentId = preg_match('/^variant-(.+)-\d+$/', $id, $match) === 1 ? $match[1] : $id;
                    $mapping[$parentId] = 'SW-' . strtoupper($parentId);
                }

                return $mapping;
            },
        );

        return new DynamicCategoryProducts(
            $this->createMock(Connection::class),
            $productHelper,
            $eventsWriter,
            $logger ?? $this->createMock(LoggerInterface::class),
        );
    }
}
