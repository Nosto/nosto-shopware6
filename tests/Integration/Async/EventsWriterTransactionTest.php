<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Integration\Async;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Nosto\NostoIntegration\Async\EventsWriter;
use Nosto\NostoIntegration\Service\ChangelogClaimService;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * A change written inside an outer transaction, as an import does, is invisible to other connections
 * until it commits. A sync on another connection must not be able to claim and delete the only row
 * covering that change before then. Runs against a real database with two connections, and commits,
 * so it cannot use the transaction-per-test behaviour.
 */
final class EventsWriterTransactionTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    private Connection $syncConnection;

    private string $entityType;

    protected function setUp(): void
    {
        $this->connection = $this->getContainer()->get(Connection::class);
        $this->syncConnection = DriverManager::getConnection($this->connection->getParams());
        // Fail fast instead of hanging the suite if the claim ever waits for the open transaction.
        $this->syncConnection->executeStatement('SET SESSION innodb_lock_wait_timeout = 5');
        $this->entityType = 'test_' . Uuid::randomHex();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        $this->connection->executeStatement(
            'DELETE FROM `nosto_integration_entity_changelog` WHERE `entity_type` = :entityType',
            [
                'entityType' => $this->entityType,
            ],
        );
        $this->syncConnection->close();
    }

    public function testAChangeInsideAnOuterTransactionKeepsItsOwnRowWhenASyncDeletesThePendingOne(): void
    {
        $entityId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        /** @var EventsWriter $eventsWriter */
        $eventsWriter = $this->getContainer()->get(EventsWriter::class);

        // An earlier change is already pending.
        $eventsWriter->writeEvent($this->entityType, $entityId, $context, 'SW-1');

        // An import changes the entity again inside its own transaction.
        $this->connection->beginTransaction();
        $eventsWriter->writeEvent($this->entityType, $entityId, $context, 'SW-1');

        // Meanwhile a sync claims the pending row, loads the not yet committed data and deletes the row.
        $claims = new ChangelogClaimService($this->syncConnection);
        $jobId = Uuid::randomHex();
        self::assertSame(1, $claims->claimBatch($this->entityType, $jobId, 1));
        $claimedRowIds = $this->syncConnection->fetchFirstColumn(
            'SELECT LOWER(HEX(`id`)) FROM `nosto_integration_entity_changelog` WHERE `claimed_by_job_id` = :jobId',
            [
                'jobId' => Uuid::fromHexToBytes($jobId),
            ],
        );
        self::assertSame(1, $claims->deleteClaimed($claimedRowIds, $jobId));

        $this->connection->commit();

        // The import's change still has a pending row for the next run.
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `nosto_integration_entity_changelog` '
            . 'WHERE `entity_type` = :entityType AND `claimed_by_job_id` IS NULL',
            [
                'entityType' => $this->entityType,
            ],
        ));
    }
}
