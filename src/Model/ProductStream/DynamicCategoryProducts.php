<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Model\ProductStream;

use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reads dynamic product group membership from Shopware's product_stream_mapping table and queues
 * product syncs for products whose dynamic categories changed.
 */
class DynamicCategoryProducts
{
    private const CHUNK_SIZE = 500;

    /**
     * Above this many joined products the whole group is queued as one changelog row.
     */
    private const MAX_SINGLE_PRODUCT_EVENTS = 1000;

    public function __construct(
        private readonly Connection $connection,
        private readonly ProductHelper $productHelper,
        private readonly EventsWriter $eventsWriter,
    ) {
    }

    /**
     * @return list<string>
     */
    public function getProductIds(string $streamId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(`product_id`)) FROM `product_stream_mapping` WHERE `product_stream_id` = :streamId',
            [
                'streamId' => Uuid::fromHexToBytes($streamId),
            ],
        );

        return $ids;
    }

    public function isUsedByDynamicCategory(string $streamId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM `category`
             WHERE `product_stream_id` = :streamId
               AND `product_assignment_type` = :assignmentType
               AND `version_id` = :versionId
             LIMIT 1',
            [
                'streamId' => Uuid::fromHexToBytes($streamId),
                'assignmentType' => CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT_STREAM,
                'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ],
        );
    }

    /**
     * Queues the products that joined or left a group.
     *
     * Joined products are still in the group, so when there are many of them the whole group is
     * queued as one changelog row instead, which the changelog job reads in batches. Products
     * that left are no longer in the group and can only be queued one by one.
     *
     * @param list<string> $previousProductIds
     * @param list<string> $currentProductIds
     */
    public function queueMembershipChange(
        string $streamId,
        array $previousProductIds,
        array $currentProductIds,
        Context $context,
    ): void {
        $previous = array_flip($previousProductIds);
        $current = array_flip($currentProductIds);
        $joined = array_keys(array_diff_key($current, $previous));
        $left = array_keys(array_diff_key($previous, $current));

        if (count($joined) > self::MAX_SINGLE_PRODUCT_EVENTS) {
            $this->eventsWriter->writeEvent(
                EventsWriter::DYNAMIC_CATEGORY_PRODUCT_STREAM_ENTITY_NAME,
                $streamId,
                $context,
            );
            $joined = [];
        }

        $this->queueProductSync([...$joined, ...$left], $context);
    }

    /**
     * @param list<string> $productIds
     */
    private function queueProductSync(array $productIds, Context $context): void
    {
        foreach (array_chunk($productIds, self::CHUNK_SIZE) as $chunk) {
            $this->eventsWriter->writeProductEvents(
                $this->productHelper->loadOrderNumberMapping($chunk, $context),
                $context,
            );
        }
    }
}
