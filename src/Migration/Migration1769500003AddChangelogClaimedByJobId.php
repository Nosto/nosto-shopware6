<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Adds the job that claimed a changelog row. A claimed row is already handed to a sync, so a new
 * change to the same entity must queue a new row instead of relying on it.
 */
class Migration1769500003AddChangelogClaimedByJobId extends MigrationStep
{
    private const TABLE = 'nosto_integration_entity_changelog';

    private const COLUMN = 'claimed_by_job_id';

    private const INDEX = 'idx_nosto_entity_changelog_claim';

    public function getCreationTimestamp(): int
    {
        return 1769500003;
    }

    /**
     * @throws Exception
     */
    public function update(Connection $connection): void
    {
        if (!$connection->createSchemaManager()->tablesExist([self::TABLE])) {
            return;
        }

        // A nullable column at the end of the table is added in place, without a table rebuild.
        $this->addColumn($connection, self::TABLE, self::COLUMN, 'BINARY(16)');

        if ($this->indexExists($connection, self::TABLE, self::INDEX)) {
            return;
        }

        // InnoDB appends the primary key, so this also serves the claim and fetch ordering by id.
        $sql = 'ALTER TABLE `' . self::TABLE . '` ADD INDEX `' . self::INDEX . '` (`entity_type`, `' . self::COLUMN . '`)';

        try {
            $connection->executeStatement($sql . ', ALGORITHM=INPLACE, LOCK=NONE');
        } catch (Exception) {
            // Online index creation is not available on this server: let it pick the algorithm.
            $connection->executeStatement($sql);
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
