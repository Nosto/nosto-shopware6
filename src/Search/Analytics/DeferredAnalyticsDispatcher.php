<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Search\Analytics;

use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Executes analytics after Symfony has sent the response to the shopper.
 */
final class DeferredAnalyticsDispatcher implements EventSubscriberInterface
{
    private const REQUEST_ATTRIBUTE = 'nostoDeferredAnalytics';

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
    public function defer(Request $request, string $errorMessage, Closure $callback): void
    {
        /** @var list<array{errorMessage: string, callback: Closure(): void}> $callbacks */
        $callbacks = $request->attributes->get(self::REQUEST_ATTRIBUTE, []);
        $callbacks[] = [
            'errorMessage' => $errorMessage,
            'callback' => $callback,
        ];
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $callbacks);
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        /** @var list<array{errorMessage: string, callback: Closure(): void}> $callbacks */
        $callbacks = $request->attributes->get(self::REQUEST_ATTRIBUTE, []);
        $request->attributes->remove(self::REQUEST_ATTRIBUTE);

        foreach ($callbacks as $deferred) {
            try {
                ($deferred['callback'])();
            } catch (\Throwable $e) {
                $this->logger->error($deferred['errorMessage'] . $e->getMessage());
            }
        }
    }
}
