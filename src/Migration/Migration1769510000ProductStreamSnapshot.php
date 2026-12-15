<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1769510000ProductStreamSnapshot extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1769510000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `nosto_integration_product_stream_snapshot` (
                `product_stream_id` BINARY(16) NOT NULL,
                `product_id` BINARY(16) NOT NULL,
                PRIMARY KEY (`product_stream_id`, `product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
