<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Subscriber;

use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Nosto\NostoIntegration\Subscriber\ListingDiagnosticsSubscriber;
use Nosto\Result\Graphql\Search\SearchResult;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ListingDiagnosticsSubscriberTest extends TestCase
{
    public function testPublishesTimingsSourcesAndCountsForMainResponse(): void
    {
        $request = $this->request();
        $request->server->set('REQUEST_TIME_FLOAT', microtime(true) - 0.1);
        $start = hrtime(true) - 90_000_000;
        ListingDiagnostics::recordInterval($request, 'facet', $start, $start + 12_500_000);
        ListingDiagnostics::recordInterval($request, 'cm', $start + 12_500_000, $start + 52_500_000);
        ListingDiagnostics::recordInterval($request, 'hydration', $start + 52_500_000, $start + 54_500_000);
        ListingDiagnostics::recordInterval($request, 'twig', $start + 54_500_000, $start + 84_500_000);
        $request->attributes->set(ListingDiagnostics::LISTING_SOURCE, 'shopware-fallback');
        $request->attributes->set(ListingDiagnostics::FACET_SOURCE, 'nosto-cache');
        $request->attributes->set(ListingDiagnostics::PRODUCT_COUNTS, [
            'hit_count' => 4,
            'hits_with_product_id' => 2,
        ]);
        ListingDiagnostics::recordLoadedProducts($request, 0);

        $headers = $this->handle($request)->headers;
        self::assertSame('12.50ms', $headers->get('X-Nosto-Facet'));
        self::assertSame('40.00ms', $headers->get('X-Nosto-CM'));
        self::assertSame('2.00ms', $headers->get('X-Nosto-Hydration'));
        self::assertSame('30.00ms', $headers->get('X-Nosto-Twig'));
        self::assertFalse($headers->has('X-Nosto-Search'));
        self::assertGreaterThanOrEqual(100.0, (float) $headers->get('X-Nosto-Server-Time'));
        self::assertSame('shopware-fallback', $headers->get('X-Nosto-Listing-Source'));
        self::assertSame('nosto-cache', $headers->get('X-Nosto-Facet-Source'));
        self::assertSame('4', $headers->get('X-Nosto-Hits-Returned'));
        self::assertSame('2', $headers->get('X-Nosto-Hits-With-Product-Id'));
        self::assertSame('0', $headers->get('X-Nosto-Shopware-Products-Loaded'));
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/',
            (string) $headers->get('X-Nosto-Measured-At'),
        );
    }

    public function testShowsZeroHitsAndOmitsUnavailableStagesOnFacetResponses(): void
    {
        $request = $this->request('/widgets/search/filter');
        $request->server->remove('REQUEST_TIME_FLOAT');
        ListingDiagnostics::recordInterval($request, 'facet', 1, 1);
        $request->attributes->set(ListingDiagnostics::FACET_SOURCE, 'nosto-api');
        $request->attributes->set(ListingDiagnostics::PRODUCT_COUNTS, [
            'hit_count' => 0,
            'hits_with_product_id' => 0,
        ]);

        $headers = $this->handle($request)->headers;
        self::assertSame('0.00ms', $headers->get('X-Nosto-Facet'));
        self::assertSame('nosto-api', $headers->get('X-Nosto-Facet-Source'));
        self::assertFalse($headers->has('X-Nosto-Server-Time'));
        self::assertFalse($headers->has('X-Nosto-Twig'));
        self::assertFalse($headers->has('X-Nosto-Listing-Source'));
        self::assertSame('0', $headers->get('X-Nosto-Hits-Returned'));
        self::assertSame('0', $headers->get('X-Nosto-Hits-With-Product-Id'));
        self::assertFalse($headers->has('X-Nosto-Shopware-Products-Loaded'));
        self::assertFalse($headers->has('X-Nosto-Pre-Listing'));
        self::assertFalse($headers->has('X-Nosto-Listing-Processing'));
        self::assertFalse($headers->has('X-Nosto-Post-Twig'));
        self::assertFalse($headers->has('X-Nosto-Unmeasured'));
    }

    public function testPublishesTheShopwarePhasesAndUnmeasuredTime(): void
    {
        $request = $this->request();
        $request->server->set('REQUEST_TIME_FLOAT', microtime(true) - 0.1);
        $now = hrtime(true);
        ListingDiagnostics::recordInterval($request, 'listing', $now - 80_000_000, $now - 40_000_000);
        ListingDiagnostics::recordInterval($request, 'cm', $now - 75_000_000, $now - 55_000_000);
        ListingDiagnostics::recordInterval($request, 'twig', $now - 30_000_000, $now - 10_000_000);

        $headers = $this->handle($request)->headers;
        self::assertSame('20.00ms', $headers->get('X-Nosto-Listing-Processing'));
        self::assertTrue($headers->has('X-Nosto-Pre-Listing'));
        self::assertTrue($headers->has('X-Nosto-Post-Twig'));
        self::assertEqualsWithDelta(10.0, (float) $headers->get('X-Nosto-Unmeasured'), 0.02);
    }

    public function testOmitsHeadersWhenDisabledForTheSalesChannel(): void
    {
        $request = $this->request(enabled: false);
        self::assertSame('result', ListingDiagnostics::measure($request, 'search', static fn () => 'result'));
        ListingDiagnostics::recordInterval($request, 'listing', 1, 2);
        ListingDiagnostics::recordProductHits($request, new SearchResult((object) [
            'products' => (object) [],
        ]));
        ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'nosto');
        self::assertSame([], ListingDiagnostics::requestTimings($request, 2, null));
        self::assertFalse($request->attributes->has(ListingDiagnostics::PRODUCT_COUNTS));
        self::assertFalse($request->attributes->has(ListingDiagnostics::LISTING_SOURCE));

        $headers = $this->handle($request)->headers;
        self::assertFalse($headers->has('X-Nosto-Search'));
        self::assertFalse($headers->has('X-Nosto-Measured-At'));
    }

    public function testOmitsHeadersWhenTheSettingCannotBeRead(): void
    {
        $request = $this->request(enabled: null);
        ListingDiagnostics::measure($request, 'search', static fn () => null);
        self::assertFalse(ListingDiagnostics::hasMeasurements($request));

        $headers = $this->handle($request)->headers;
        self::assertFalse($headers->has('X-Nosto-Search'));
    }

    public function testOmitsHeadersForSubrequestsAndUnrelatedResponses(): void
    {
        $request = $this->request();
        self::assertFalse($this->handle($request)->headers->has('X-Nosto-Measured-At'));

        ListingDiagnostics::measure($request, 'search', static fn () => null);
        self::assertTrue($this->handle($request)->headers->has('X-Nosto-Search'));
        self::assertFalse($this->handle($request, HttpKernelInterface::SUB_REQUEST)->headers->has('X-Nosto-Search'));
        self::assertFalse($this->handle($request)->headers->has('X-Nosto-Shopware-Products-Loaded'));
    }

    private function request(string $url = '/', ?bool $enabled = true): Request
    {
        $request = Request::create($url);
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn('test-sales-channel');
        $context->method('getLanguageId')->willReturn('test-language');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $context);

        $configProvider = $this->createMock(ConfigProvider::class);
        $setting = $configProvider->expects(self::once())->method('isEnabledListingDiagnosticsHeaders')->with(
            'test-sales-channel',
            'test-language',
        );
        if ($enabled === null) {
            $setting->willThrowException(new RuntimeException('Config unavailable'));
        } else {
            $setting->willReturn($enabled);
        }

        ListingDiagnostics::initialize($request, $configProvider, $context);
        ListingDiagnostics::initialize($request, $configProvider, $context);

        return $request;
    }

    private function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): Response
    {
        $response = new Response();
        $event = new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, $type, $response);
        (new ListingDiagnosticsSubscriber())->onKernelResponse($event);

        return $response;
    }
}
