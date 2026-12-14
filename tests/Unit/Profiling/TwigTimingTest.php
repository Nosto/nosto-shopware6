<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Profiling;

use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Profiling\TwigTiming;
use Nosto\NostoIntegration\Profiling\TwigTimingCompilerPass;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class TwigTimingTest extends TestCase
{
    public function testNestedRenderingIsRecordedOnlyWhenTheOuterRenderFinishes(): void
    {
        $stack = new RequestStack();
        $request = new Request();
        $stack->push($request);
        $this->enableDiagnostics($request);
        ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'nosto');
        $timing = new TwigTiming($stack);

        $timing->start('twig-rendering', 'shopware', []);
        $timing->start('twig-rendering', 'shopware', []);
        $timing->stop('twig-rendering');
        self::assertFalse(isset(ListingDiagnostics::requestTimings($request, hrtime(true), null)['twig']));

        $timing->stop('twig-rendering');
        $firstDuration = ListingDiagnostics::requestTimings($request, hrtime(true), null)['twig'];
        self::assertGreaterThanOrEqual(0, $firstDuration);

        $timing->start('twig-rendering', 'shopware', []);
        $timing->stop('twig-rendering');
        self::assertGreaterThanOrEqual(
            $firstDuration,
            ListingDiagnostics::requestTimings($request, hrtime(true), null)['twig'],
        );
    }

    public function testIgnoresUnrelatedRequestsAndTraces(): void
    {
        $stack = new RequestStack();
        $request = new Request();
        $stack->push($request);
        $timing = new TwigTiming($stack);
        $timing->start('twig-rendering', 'shopware', []);
        $timing->stop('twig-rendering');
        self::assertFalse(isset(ListingDiagnostics::requestTimings($request, hrtime(true), null)['twig']));

        $this->enableDiagnostics($request);
        ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'nosto');
        $timing->start('other-trace', 'shopware', []);
        $timing->stop('other-trace');
        self::assertFalse(isset(ListingDiagnostics::requestTimings($request, hrtime(true), null)['twig']));
    }

    public function testRegistersTheTwigIntegrationAlongsideExistingIntegrations(): void
    {
        $container = new ContainerBuilder();
        $parameter = 'shopware.profiler.integrations';
        $container->setParameter($parameter, [
            'Symfony',
        ]);

        $pass = new TwigTimingCompilerPass();
        $pass->process($container);
        $pass->process($container);

        self::assertSame([
            'Symfony',
            TwigTiming::class,
        ], $container->getParameter($parameter));
    }

    private function enableDiagnostics(Request $request): void
    {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isEnabledListingDiagnosticsHeaders')->willReturn(true);
        ListingDiagnostics::initialize($request, $configProvider, $this->createMock(SalesChannelContext::class));
    }
}
