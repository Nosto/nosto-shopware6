<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Service;

use ArrayIterator;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Nosto\NostoIntegration\Async\OrderSyncMessage;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Model\Operation\CategorySyncHandler;
use Nosto\NostoIntegration\Model\Operation\ExchangeRateSyncHandler;
use Nosto\NostoIntegration\Model\Operation\MarketingPermissionSyncHandler;
use Nosto\NostoIntegration\Model\Operation\OrderSyncHandler;
use Nosto\NostoIntegration\Model\Operation\ProductSyncHandler;
use Nosto\NostoIntegration\Service\QueuedJobIdProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\TransportInterface;

final class QueuedJobIdProviderTest extends TestCase
{
    public function testGetJobIdsCollectsOnlyTheOwnJobIdOfEachQueuedJobMessage(): void
    {
        $firstJobId = Uuid::randomHex();
        $secondJobId = Uuid::randomHex();
        $connection = $this->createConnection([
            $this->createRow(
                'Nosto\\NostoIntegration\\Async\\ProductSyncMessage',
                sprintf(
                    '{"jobId":"%s","parentJobId":"%s","ids":{"%s":"SKU-1"},"context":{"id":"%s"}}',
                    strtoupper($firstJobId),
                    Uuid::randomHex(),
                    Uuid::randomHex(),
                    Uuid::randomHex(),
                ),
            ),
            $this->createRow(
                'Nosto\\NostoIntegration\\Async\\CategorySyncMessage',
                sprintf('{"parentJobId":"%s", "jobId" : "%s"}', Uuid::randomHex(), $secondJobId),
            ),
            $this->createRow(
                'Nosto\\NostoIntegration\\Async\\ProductSyncMessage',
                sprintf('{"jobId":"%s"}', $firstJobId),
            ),
        ]);

        $jobIds = $this->createProvider($connection)->getJobIds();

        self::assertSame([$firstJobId, $secondJobId], array_keys($jobIds));
    }

    public function testGetJobIdsIgnoresMessagesThatAreNotNostoJobMessages(): void
    {
        $jobId = Uuid::randomHex();
        $connection = $this->createConnection([
            $this->createRow(
                'Nosto\\NostoIntegration\\Service\\ScheduledTask\\OrphanedJobRecoveryScheduledTask',
                '{"taskId":"' . Uuid::randomHex() . '"}',
            ),
            $this->createRow('Shopware\\Core\\Framework\\MessageQueue\\Foo', '{"jobId":"' . Uuid::randomHex() . '"}'),
            [
                'headers' => 'not json',
                'body' => '{}',
            ],
            $this->createRow('Nosto\\NostoIntegration\\Async\\ProductSyncMessage', '{"jobId":"' . $jobId . '"}'),
        ]);

        $jobIds = $this->createProvider($connection)->getJobIds();

        self::assertSame([$jobId], array_keys($jobIds));
    }

    public function testGetJobIdsFailsInsteadOfGuessingWhenAJobMessageCannotBeRead(): void
    {
        $connection = $this->createConnection([
            $this->createRow('Nosto\\NostoIntegration\\Async\\ProductSyncMessage', 'not a readable message'),
        ]);

        $this->expectException(RuntimeException::class);

        $this->createProvider($connection)->getJobIds();
    }

    public function testGetJobIdsSkipsTheFailedQueue(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('iterateAssociative')
            ->with(
                $this->callback(
                    static fn (string $query): bool => str_contains($query, '`queue_name` <> :failedQueue'),
                ),
                $this->callback(static fn (array $params): bool => $params['failedQueue'] === 'failed'),
            )
            ->willReturn(new ArrayIterator([]));

        $this->createProvider($connection)->getJobIds();
    }

    public function testGetJobIdsReturnsNothingForAnEmptyQueue(): void
    {
        self::assertSame([], $this->createProvider($this->createConnection([]))->getJobIds());
    }

    public function testIsAvailableWhenNostoJobMessagesGoToADoctrineTransport(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        self::assertTrue($this->createProvider($this->createMock(Connection::class), logger: $logger)->isAvailable());
    }

    public function testIsNotAvailableWhenNostoJobMessagesGoToAnotherTransport(): void
    {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routing: [
                AsyncMessageInterface::class => ['rabbitmq'],
            ],
        );

        self::assertFalse($provider->isAvailable());
    }

    public function testIsNotAvailableWhenARoutingOverwriteSendsOneNostoJobMessageToAnotherTransport(): void
    {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routingOverwrite: [
                ProductSyncMessage::class => 'rabbitmq',
            ],
        );

        self::assertFalse($provider->isAvailable());
    }

    public function testIsNotAvailableWhenARoutingOverwriteSendsAllAsyncMessagesToAnotherTransport(): void
    {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routingOverwrite: [
                AsyncMessageInterface::class => ['rabbitmq'],
            ],
        );

        self::assertFalse($provider->isAvailable());
    }

    public function testIsAvailableWhenARoutingOverwriteSendsNostoJobMessagesToAnotherDoctrineTransport(): void
    {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routing: [
                AsyncMessageInterface::class => ['rabbitmq'],
            ],
            routingOverwrite: [
                AsyncMessageInterface::class => 'low_priority',
            ],
        );

        self::assertTrue($provider->isAvailable());
    }

    public function testIsNotAvailableWhenNostoJobMessagesAreNotQueued(): void
    {
        self::assertFalse($this->createProvider($this->createMock(Connection::class), routing: [])->isAvailable());
    }

    public function testIsNotAvailableAndLogsWhenTheTransportCannotBeFound(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('Unable to find the transport of the queued Nosto job messages'));
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routingOverwrite: [
                ProductSyncMessage::class => 'unknown',
            ],
            logger: $logger,
        );

        self::assertFalse($provider->isAvailable());
    }

    public function testGetJobIdsReadsTheTableTheDoctrineTransportUses(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('iterateAssociative')
            ->with($this->stringContains('FROM `custom_queue`'))
            ->willReturn(new ArrayIterator([]));

        $provider = $this->createProvider($connection, queueTable: 'custom_queue');

        self::assertTrue($provider->isAvailable());
        self::assertSame([], $provider->getJobIds());
    }

    public function testIsNotAvailableWhenTheDoctrineTransportUsesAnotherConnection(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('iterateAssociative');
        $provider = $this->createProvider($connection, queueTable: null);

        self::assertFalse($provider->isAvailable());

        $this->expectException(RuntimeException::class);
        $provider->getJobIds();
    }

    #[DataProvider('unsafeTableNameProvider')]
    public function testIsNotAvailableWhenTheQueueTableNameIsNotAPlainName(string $tableName): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('iterateAssociative');
        $provider = $this->createProvider($connection, queueTable: $tableName);

        self::assertFalse($provider->isAvailable());

        $this->expectException(RuntimeException::class);
        $provider->getJobIds();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeTableNameProvider(): iterable
    {
        yield 'other database' => ['other_db.queue'];
        yield 'backtick' => ['x`; DROP TABLE product; --'];
        yield 'trailing newline' => ["messenger_messages\n"];
    }

    public function testGetJobIdsReadsEveryTableOfTheTransportsOnce(): void
    {
        $tables = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))
            ->method('iterateAssociative')
            ->willReturnCallback(static function (string $query) use (&$tables): ArrayIterator {
                preg_match('/FROM `([^`]+)`/', $query, $matches);
                $tables[] = $matches[1] ?? '';

                return new ArrayIterator([]);
            });
        $provider = $this->createProvider(
            $connection,
            routingOverwrite: [
                OrderSyncMessage::class => ['async', 'low_priority'],
                ProductSyncMessage::class => 'low_priority',
            ],
            queueTable: 'messenger_messages',
            lowPriorityTable: 'low_priority_messages',
        );

        $provider->getJobIds();

        self::assertSame(['messenger_messages', 'low_priority_messages'], $tables);
    }

    public function testATableSharedByTwoTransportsIsReadOnce(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('iterateAssociative')
            ->with($this->stringContains('FROM `messenger_messages`'))
            ->willReturn(new ArrayIterator([]));
        $provider = $this->createProvider(
            $connection,
            routingOverwrite: [
                OrderSyncMessage::class => ['async', 'low_priority'],
            ],
        );

        $provider->getJobIds();
    }

    public function testJobTypesThatGoToTheSameTransportShareAGroup(): void
    {
        self::assertSame(
            [
                [
                    CategorySyncHandler::HANDLER_CODE,
                    ExchangeRateSyncHandler::HANDLER_CODE,
                    OrderSyncHandler::HANDLER_CODE,
                    ProductSyncHandler::HANDLER_CODE,
                ],
                [MarketingPermissionSyncHandler::HANDLER_CODE],
            ],
            $this->createProvider($this->createMock(Connection::class))->getJobTypesByTransport(),
        );
    }

    public function testAnExactClassRoutingOverwriteWinsOverAnInterfaceOne(): void
    {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routingOverwrite: [
                AsyncMessageInterface::class => 'rabbitmq',
                ProductSyncMessage::class => 'async',
            ],
        );

        self::assertSame(
            [
                [
                    CategorySyncHandler::HANDLER_CODE,
                    ExchangeRateSyncHandler::HANDLER_CODE,
                    OrderSyncHandler::HANDLER_CODE,
                ],
                [MarketingPermissionSyncHandler::HANDLER_CODE],
                [ProductSyncHandler::HANDLER_CODE],
            ],
            $provider->getJobTypesByTransport(),
        );
    }

    /**
     * @param string|list<string>|null $emptyTransportNames
     */
    #[DataProvider('emptyTransportNamesProvider')]
    public function testAnEmptyExactClassRoutingOverwriteUsesTheDefaultRoutingInsteadOfAnInterfaceOne(
        string|array|null $emptyTransportNames,
    ): void {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routingOverwrite: [
                AsyncMessageInterface::class => 'rabbitmq',
                ProductSyncMessage::class => $emptyTransportNames,
            ],
        );

        self::assertSame(
            [
                [
                    CategorySyncHandler::HANDLER_CODE,
                    ExchangeRateSyncHandler::HANDLER_CODE,
                    OrderSyncHandler::HANDLER_CODE,
                ],
                [MarketingPermissionSyncHandler::HANDLER_CODE],
                [ProductSyncHandler::HANDLER_CODE],
            ],
            $provider->getJobTypesByTransport(),
        );
    }

    /**
     * @return iterable<string, array{string|list<string>|null}>
     */
    public static function emptyTransportNamesProvider(): iterable
    {
        yield 'null' => [null];
        yield 'empty list' => [[]];
        yield 'empty string' => [''];
    }

    public function testShopwareVersionsWithoutRoutingOverwritesUseTheDefaultRouting(): void
    {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            parameterBag: new ParameterBag(),
        );

        self::assertTrue($provider->isAvailable());
        self::assertSame(
            [
                [
                    CategorySyncHandler::HANDLER_CODE,
                    ExchangeRateSyncHandler::HANDLER_CODE,
                    OrderSyncHandler::HANDLER_CODE,
                    ProductSyncHandler::HANDLER_CODE,
                ],
                [MarketingPermissionSyncHandler::HANDLER_CODE],
            ],
            $provider->getJobTypesByTransport(),
        );
    }

    public function testTheOrderOfTheTransportsDoesNotSplitAGroup(): void
    {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routingOverwrite: [
                OrderSyncMessage::class => ['async', 'rabbitmq'],
                ProductSyncMessage::class => ['rabbitmq', 'async'],
            ],
        );

        self::assertSame(
            [
                [CategorySyncHandler::HANDLER_CODE, ExchangeRateSyncHandler::HANDLER_CODE],
                [MarketingPermissionSyncHandler::HANDLER_CODE],
                [OrderSyncHandler::HANDLER_CODE, ProductSyncHandler::HANDLER_CODE],
            ],
            $provider->getJobTypesByTransport(),
        );
    }

    public function testThereAreNoJobTypeGroupsWhenTheTransportCannotBeFound(): void
    {
        $provider = $this->createProvider(
            $this->createMock(Connection::class),
            routingOverwrite: [
                ProductSyncMessage::class => 'unknown',
            ],
        );

        self::assertSame([], $provider->getJobTypesByTransport());
    }

    /**
     * isAvailable() turns every error into a warning, so a failed check inside a test transport shows up here.
     */
    private function createLoggerWithoutWarnings(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        return $logger;
    }

    /**
     * A Doctrine transport that only reports its table for the plugin's own connection, like Symfony's does.
     */
    private function createDoctrineTransport(Connection $connection, ?string $queueTable): DoctrineTransport
    {
        $transport = $this->createMock(DoctrineTransport::class);
        $transport->method('configureSchema')->willReturnCallback(
            static function (Schema $schema, Connection $forConnection, Closure $isSameDatabase) use (
                $connection,
                $queueTable,
            ): void {
                self::assertSame($connection, $forConnection);
                self::assertFalse($isSameDatabase(static fn (): int => 0));
                if ($queueTable !== null) {
                    $schema->createTable($queueTable);
                }
            },
        );

        return $transport;
    }

    private function createProvider(
        Connection $connection,
        array $routing = [
            AsyncMessageInterface::class => ['async'],
        ],
        array $routingOverwrite = [],
        ?LoggerInterface $logger = null,
        ?ParameterBag $parameterBag = null,
        ?string $queueTable = 'messenger_messages',
        ?string $lowPriorityTable = null,
    ): QueuedJobIdProvider {
        $doctrineTransport = $this->createDoctrineTransport($connection, $queueTable);
        $lowPriorityTransport = $this->createDoctrineTransport($connection, $lowPriorityTable ?? $queueTable);
        $rabbitMqTransport = $this->createMock(TransportInterface::class);
        $transports = new ServiceLocator([
            'async' => static fn (): DoctrineTransport => $doctrineTransport,
            'low_priority' => static fn (): DoctrineTransport => $lowPriorityTransport,
            'rabbitmq' => static fn (): TransportInterface => $rabbitMqTransport,
        ]);

        return new QueuedJobIdProvider(
            $connection,
            new SendersLocator($routing, $transports),
            $parameterBag ?? new ParameterBag([
                'shopware.messenger.routing_overwrite' => $routingOverwrite,
            ]),
            $logger ?? $this->createLoggerWithoutWarnings(),
        );
    }

    /**
     * @param list<array{headers: string, body: string}> $rows
     */
    private function createConnection(array $rows): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('iterateAssociative')->willReturn(new ArrayIterator($rows));

        return $connection;
    }

    /**
     * @return array{headers: string, body: string}
     */
    private function createRow(string $messageClass, string $body): array
    {
        return [
            'headers' => (string) json_encode([
                'type' => $messageClass,
                'Content-Type' => 'application/json',
            ]),
            'body' => $body,
        ];
    }
}
