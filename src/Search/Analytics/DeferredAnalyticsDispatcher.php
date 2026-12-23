<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Search\Analytics;

use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Executes analytics after Symfony has sent the response to the shopper.
 */
final class DeferredAnalyticsDispatcher implements EventSubscriberInterface
{
    /**
     * @var list<array{errorMessage: string, callback: Closure(): void}>
     */
    private array $callbacks = [];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => 'onTerminate',
        ];
    }

    /**
     * @param Closure(): void $callback
     */
    public function defer(string $errorMessage, Closure $callback): void
    {
        $this->callbacks[] = [
            'errorMessage' => $errorMessage,
            'callback' => $callback,
        ];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $callbacks = $this->callbacks;
        $this->callbacks = [];

        foreach ($callbacks as $deferred) {
            try {
                ($deferred['callback'])();
            } catch (\Throwable $e) {
                $this->logger->error($deferred['errorMessage'] . $e->getMessage());
            }
        }
    }
}
