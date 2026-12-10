<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Nosto\NostoIntegration\Async\CategorySyncMessage;
use Nosto\NostoIntegration\Async\ExchangeRateSyncMessage;
use Nosto\NostoIntegration\Async\MarketingPermissionSyncMessage;
use Nosto\NostoIntegration\Async\OrderSyncMessage;
use Nosto\NostoIntegration\Async\ProductSyncMessage;
use Nosto\NostoIntegration\Model\Operation\CategorySyncHandler;
use Nosto\NostoIntegration\Model\Operation\ExchangeRateSyncHandler;
use Nosto\NostoIntegration\Model\Operation\MarketingPermissionSyncHandler;
use Nosto\NostoIntegration\Model\Operation\OrderSyncHandler;
use Nosto\NostoIntegration\Model\Operation\ProductSyncHandler;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Throwable;

class QueuedJobIdProvider
{
    private const FAILED_QUEUE = 'failed';

    private const JOB_MESSAGE_NAMESPACE = 'Nosto\\NostoIntegration\\Async\\';

    private const PLAIN_TABLE_NAME = '/^[A-Za-z0-9_]+\z/';

    /**
     * Messages of child jobs, with the job type they create. Marketing permission messages are not queued by default.
     */
    private const CHILD_JOB_MESSAGES = [
        CategorySyncMessage::class => CategorySyncHandler::HANDLER_CODE,
        ExchangeRateSyncMessage::class => ExchangeRateSyncHandler::HANDLER_CODE,
        MarketingPermissionSyncMessage::class => MarketingPermissionSyncHandler::HANDLER_CODE,
        OrderSyncMessage::class => OrderSyncHandler::HANDLER_CODE,
        ProductSyncMessage::class => ProductSyncHandler::HANDLER_CODE,
    ];

    private const ROUTING_OVERWRITE_PARAMETER = 'shopware.messenger.routing_overwrite';

    /**
     * @var array<string, string|list<string>|null>
     */
    private readonly array $routingOverwrite;

    public function __construct(
        private readonly Connection $connection,
        private readonly SendersLocatorInterface $sendersLocator,
        ParameterBagInterface $parameterBag,
        private readonly LoggerInterface $logger,
    ) {
        // Shopware versions before the routing overwrite setting have no such parameter and no overwrites.
        $routingOverwrite = $parameterBag->has(self::ROUTING_OVERWRITE_PARAMETER)
            ? $parameterBag->get(self::ROUTING_OVERWRITE_PARAMETER)
            : [];
        $this->routingOverwrite = is_array($routingOverwrite) ? $routingOverwrite : [];
    }

    /**
     * The queued messages can only be read when every queued Nosto child job message goes to a Doctrine transport
     * whose table can be read.
     */
    public function isAvailable(): bool
    {
        try {
            return $this->findQueueTables() !== [];
        } catch (Throwable $e) {
            // Only the error type: a transport error message can contain the full DSN, including a password.
            $this->logger->warning(
                sprintf('Unable to find the transport of the queued Nosto job messages (%s).', $e::class),
            );

            return false;
        }
    }

    /**
     * The child job types grouped by the transports their messages go to, so each group shares one queue.
     * Messages that are not queued form a group without a transport. Empty when the routing cannot be read;
     * isAvailable() logs why.
     *
     * @return list<list<string>>
     */
    public function getJobTypesByTransport(): array
    {
        try {
            $jobTypes = [];
            foreach ($this->findTransportsByJobType() as $jobType => $transports) {
                $transportNames = array_map('strval', array_keys($transports));
                sort($transportNames);
                $jobTypes[implode(',', $transportNames)][] = $jobType;
            }

            return array_values($jobTypes);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, true>
     */
    public function getJobIds(): array
    {
        $tables = $this->findQueueTables();
        if ($tables === []) {
            throw new RuntimeException('The queued Nosto messages are not stored in a table that can be read.');
        }

        $jobIds = [];
        foreach ($tables as $table) {
            $messages = $this->connection->iterateAssociative(
                'SELECT `headers`, `body` FROM `' . $table . '` '
                . 'WHERE `queue_name` <> :failedQueue AND `headers` LIKE :needle',
                [
                    'failedQueue' => self::FAILED_QUEUE,
                    'needle' => '%NostoIntegration%',
                ],
            );

            foreach ($messages as $message) {
                if (!$this->isJobMessage((string) $message['headers'])) {
                    continue;
                }

                preg_match_all('/"jobId"\s*:\s*"([0-9a-fA-F]{32})"/', (string) $message['body'], $matches);
                if ($matches[1] === []) {
                    throw new RuntimeException('Unable to read the job id of a queued Nosto message.');
                }
                foreach ($matches[1] as $jobId) {
                    $jobIds[strtolower($jobId)] = true;
                }
            }
        }

        return $jobIds;
    }

    /**
     * The tables of the Doctrine transports the queued Nosto messages go to. Empty when any of them goes to another
     * transport, or to a table this connection cannot read, so the caller falls back to the time-based check.
     *
     * @return list<string>
     */
    private function findQueueTables(): array
    {
        $tables = [];
        foreach ($this->findTransportsByJobType() as $transports) {
            foreach ($transports as $transport) {
                if (!$transport instanceof DoctrineTransport) {
                    return [];
                }

                // A Doctrine transport adds its table to the schema only when it uses this connection.
                $schema = new Schema();
                $transport->configureSchema($schema, $this->connection, static fn (): bool => false);
                $transportTables = $schema->getTables();
                $table = count($transportTables) === 1 ? reset($transportTables)->getName() : null;
                if ($table === null || preg_match(self::PLAIN_TABLE_NAME, $table) !== 1) {
                    return [];
                }
                $tables[$table] = true;
            }
        }

        return array_map('strval', array_keys($tables));
    }

    /**
     * @return array<string, array<string, SenderInterface>>
     */
    private function findTransportsByJobType(): array
    {
        $transports = [];
        foreach (self::CHILD_JOB_MESSAGES as $messageClass => $jobType) {
            // The senders are keyed by their transport name.
            $transports[$jobType] = iterator_to_array($this->sendersLocator->getSenders(
                $this->createEnvelope($messageClass),
            ));
        }

        return $transports;
    }

    /**
     * @param class-string $messageClass
     */
    private function createEnvelope(string $messageClass): Envelope
    {
        // Only the class of the message decides where it is sent, so the message does not need any data.
        $envelope = new Envelope((new ReflectionClass($messageClass))->newInstanceWithoutConstructor());
        $transportNames = $this->findRoutingOverwrite($envelope->getMessage());

        return $transportNames === null ? $envelope : $envelope->with(new TransportNamesStamp($transportNames));
    }

    /**
     * Same lookup as Shopware's RoutingOverwriteMiddleware: the exact class first, then a parent class or interface.
     *
     * @return string|list<string>|null
     */
    private function findRoutingOverwrite(object $message): string|array|null
    {
        // An exact class entry wins even when it is empty, then the default routing is used.
        if (array_key_exists($message::class, $this->routingOverwrite)) {
            $transportNames = $this->routingOverwrite[$message::class];
        } else {
            $transportNames = null;
            foreach ($this->routingOverwrite as $class => $classTransportNames) {
                if ($message instanceof $class) {
                    $transportNames = $classTransportNames;
                    break;
                }
            }
        }

        return $transportNames === [] || $transportNames === '' ? null : $transportNames;
    }

    private function isJobMessage(string $headers): bool
    {
        $decodedHeaders = json_decode($headers, true);
        $type = is_array($decodedHeaders) ? ($decodedHeaders['type'] ?? null) : null;

        return is_string($type) && str_starts_with($type, self::JOB_MESSAGE_NAMESPACE);
    }
}
