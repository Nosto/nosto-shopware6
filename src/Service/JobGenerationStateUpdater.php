<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

class JobGenerationStateUpdater
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function completeGeneration(string $jobId, int $childCount): void
    {
        $this->connection->executeStatement(
            'UPDATE `nosto_scheduler_job` SET `expected_child_count` = `expected_child_count` + :childCount, '
            . '`child_generation_completed` = 1 WHERE `id` = :jobId',
            [
                'childCount' => $childCount,
                'jobId' => Uuid::fromHexToBytes($jobId),
            ],
        );
    }

    public function addExpectedChildCount(string $jobId, int $childCount): void
    {
        if ($childCount === 0) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE `nosto_scheduler_job` SET `expected_child_count` = `expected_child_count` + :childCount '
            . 'WHERE `id` = :jobId',
            [
                'childCount' => $childCount,
                'jobId' => Uuid::fromHexToBytes($jobId),
            ],
        );
    }
}
