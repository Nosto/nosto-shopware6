<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

class ProductStreamSnapshotStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param list<string> $productStreamIds
     */
    public function snapshot(array $productStreamIds): void
    {
        if ($productStreamIds === []) {
            return;
        }

        $this->connection->executeStatement(
            'INSERT IGNORE INTO `nosto_integration_product_stream_snapshot` (`product_stream_id`, `product_id`) '
            . 'SELECT `product_stream_id`, `product_id` FROM `product_stream_mapping` '
            . 'WHERE `product_stream_id` IN (:ids)',
            [
                'ids' => Uuid::fromHexToBytesList($productStreamIds),
            ],
            [
                'ids' => ArrayParameterType::BINARY,
            ],
        );
    }

    /**
     * @return list<string>
     */
    public function findFormerProductIds(string $productStreamId, ?string $lastProductId, int $limit): array
    {
        $productIds = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(snapshot.`product_id`)) FROM `nosto_integration_product_stream_snapshot` snapshot '
            . 'WHERE snapshot.`product_stream_id` = :productStreamId '
            . 'AND NOT EXISTS (SELECT 1 FROM `product_stream_mapping` current '
            . 'WHERE current.`product_stream_id` = snapshot.`product_stream_id` '
            . 'AND current.`product_id` = snapshot.`product_id`) '
            . ($lastProductId === null ? '' : 'AND snapshot.`product_id` > :lastProductId ')
            . 'ORDER BY snapshot.`product_id` LIMIT ' . $limit,
            array_filter([
                'productStreamId' => Uuid::fromHexToBytes($productStreamId),
                'lastProductId' => $lastProductId === null ? null : Uuid::fromHexToBytes($lastProductId),
            ], static fn (mixed $value): bool => $value !== null),
        );

        return array_map('strval', $productIds);
    }

    public function delete(string $productStreamId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM `nosto_integration_product_stream_snapshot` WHERE `product_stream_id` = :productStreamId',
            [
                'productStreamId' => Uuid::fromHexToBytes($productStreamId),
            ],
        );
    }
}
