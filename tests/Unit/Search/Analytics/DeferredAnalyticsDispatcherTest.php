<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Search\Analytics;

use Nosto\NostoIntegration\Search\Analytics\DeferredAnalyticsDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class DeferredAnalyticsDispatcherTest extends TestCase
{
    public function testDispatchesCallbacksForTheHandledRequestWhenTerminationGetsTheOriginalRequest(): void
    {
        $dispatcher = new DeferredAnalyticsDispatcher(new NullLogger());
        $calls = 0;
        $dispatcher->defer('Unable to send analytics:', static function () use (&$calls): void {
            ++$calls;
        });

        $dispatcher->onTerminate(new TerminateEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('/original-request'),
            new Response(),
        ));

        self::assertSame(1, $calls);

        $dispatcher->onTerminate(new TerminateEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('/next-request'),
            new Response(),
        ));

        self::assertSame(1, $calls);
    }
}
