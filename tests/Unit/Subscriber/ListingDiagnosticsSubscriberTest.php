<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Subscriber;

use Nosto\NostoIntegration\Decorator\Core\Content\Product\SalesChannel\Search\ProductSearchRoute;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Nosto\NostoIntegration\Search\ProductIdentifierResolver;
use Nosto\NostoIntegration\Search\Request\Handler\SortingHandlerService;
use Nosto\NostoIntegration\Struct\NostoService;
use Nosto\NostoIntegration\Subscriber\ListingDiagnosticsSubscriber;
use Nosto\Result\Graphql\Search\SearchResult;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\AbstractListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\CompositeListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Search\AbstractProductSearchRoute;
use Shopware\Core\Content\Product\SalesChannel\Search\ProductSearchRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingCollection;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchBuilderInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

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
        ListingDiagnostics::recordInterval($request, 'analytics', $start + 54_500_000, $start + 84_500_000);
        ListingDiagnostics::recordInterval($request, 'session-params', $start + 84_500_000, $start + 89_500_000);
        $request->attributes->set(ListingDiagnostics::LISTING_SOURCE, 'shopware-fallback');
        $request->attributes->set(ListingDiagnostics::FACET_SOURCE, 'nosto-cache');
        $request->attributes->set(ListingDiagnostics::PRODUCT_COUNTS, [
            'hit_count' => 4,
            'hits_with_product_id' => 2,
        ]);
        ListingDiagnostics::recordLoadedProducts($request, 0);

        $headers = $this->handle($request)->headers;
        self::assertSame('12.50ms', $headers->get('X-Nosto-Facet-Time'));
        self::assertSame('40.00ms', $headers->get('X-Nosto-Category-Time'));
        self::assertSame('2.00ms', $headers->get('X-Nosto-Shopware-Product-Load-Time'));
        self::assertSame('30.00ms', $headers->get('X-Nosto-Analytics-Time'));
        self::assertSame('5.00ms', $headers->get('X-Nosto-Session-Params-Time'));
        self::assertFalse($headers->has('X-Nosto-Search-Time'));
        self::assertGreaterThanOrEqual(100.0, (float) $headers->get('X-Nosto-Total-Time'));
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
        self::assertSame('0.00ms', $headers->get('X-Nosto-Facet-Time'));
        self::assertSame('nosto-api', $headers->get('X-Nosto-Facet-Source'));
        self::assertFalse($headers->has('X-Nosto-Total-Time'));
        self::assertFalse($headers->has('X-Nosto-Twig'));
        self::assertFalse($headers->has('X-Nosto-Listing-Source'));
        self::assertFalse($headers->has('X-Nosto-Listing-Outcome'));
        self::assertSame('0', $headers->get('X-Nosto-Hits-Returned'));
        self::assertSame('0', $headers->get('X-Nosto-Hits-With-Product-Id'));
        self::assertFalse($headers->has('X-Nosto-Shopware-Products-Loaded'));
        self::assertFalse($headers->has('X-Nosto-Pre-Listing'));
        self::assertFalse($headers->has('X-Nosto-Listing-Processing'));
        self::assertFalse($headers->has('X-Nosto-Post-Twig'));
        self::assertFalse($headers->has('X-Nosto-Unmeasured'));
    }

    public function testOmitsHeadersWhenDisabledForTheSalesChannel(): void
    {
        $request = $this->request(enabled: false);
        self::assertSame('result', ListingDiagnostics::measure($request, 'search', static fn () => 'result'));
        ListingDiagnostics::recordInterval($request, 'analytics', 1, 2);
        ListingDiagnostics::recordProductHits($request, new SearchResult((object) [
            'products' => (object) [],
        ]));
        ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'nosto');
        ListingDiagnostics::recordListingOutcome($request, 'nosto-error');
        self::assertFalse($request->attributes->has(ListingDiagnostics::LISTING_OUTCOME));
        self::assertSame([], ListingDiagnostics::requestTimings($request));
        self::assertFalse($request->attributes->has(ListingDiagnostics::PRODUCT_COUNTS));
        self::assertFalse($request->attributes->has(ListingDiagnostics::LISTING_SOURCE));

        $headers = $this->handle($request)->headers;
        self::assertFalse($headers->has('X-Nosto-Search-Time'));
        self::assertFalse($headers->has('X-Nosto-Measured-At'));
    }

    public function testOmitsHeadersWhenTheSettingCannotBeRead(): void
    {
        $request = $this->request(enabled: null);
        ListingDiagnostics::measure($request, 'search', static fn () => null);
        self::assertFalse(ListingDiagnostics::hasMeasurements($request));

        $headers = $this->handle($request)->headers;
        self::assertFalse($headers->has('X-Nosto-Search-Time'));
    }

    public function testOmitsHeadersForSubrequestsAndUnrelatedResponses(): void
    {
        $request = $this->request();
        self::assertFalse($this->handle($request)->headers->has('X-Nosto-Measured-At'));

        ListingDiagnostics::measure($request, 'search', static fn () => null);
        self::assertTrue($this->handle($request)->headers->has('X-Nosto-Search-Time'));
        self::assertFalse(
            $this->handle($request, HttpKernelInterface::SUB_REQUEST)->headers->has('X-Nosto-Search-Time'),
        );
        self::assertFalse($this->handle($request)->headers->has('X-Nosto-Shopware-Products-Loaded'));
    }

    #[TestWith([false, false, 'nosto', 'nosto-empty'])]
    #[TestWith([true, false, 'shopware-fallback', 'nosto-empty'])]
    #[TestWith([true, true, 'shopware-fallback', 'nosto-error'])]
    #[TestWith([false, true, 'nosto', 'nosto-error'])]
    public function testSearchResponseReportsSourceAndOutcomeSeparately(
        bool $fallbackEnabled,
        bool $nostoFailed,
        string $expectedSource,
        string $expectedOutcome,
    ): void {
        $request = Request::create('/search?search=lokomo');
        $context = Context::createDefaultContext();
        $nostoService = new NostoService();
        $nostoService->enable();
        $context->addExtension('nostoService', $nostoService);
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('test-sales-channel');
        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getContext')->willReturn($context);
        $salesChannelContext->method('getSalesChannel')->willReturn($salesChannel);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, $salesChannelContext);

        $config = $this->createMock(ConfigProvider::class);
        $config->method('isEnabledListingDiagnosticsHeaders')->willReturn(true);
        $config->method('isEnabledFallbackMechanism')->willReturn($fallbackEnabled);

        $processor = $this->createMock(AbstractListingProcessor::class);
        $processor->expects(self::once())->method('prepare')->willReturnCallback(
            static function (Request $request) use ($nostoFailed): void {
                if ($nostoFailed) {
                    ListingDiagnostics::recordListingOutcome($request, 'nosto-error');
                    return;
                }
                ListingDiagnostics::recordProductHits($request, new SearchResult((object) [
                    'products' => (object) [
                        'hits' => [],
                    ],
                ]), isListingResponse: true);
            },
        );
        $processor->method('process')->willReturnCallback(
            static function (Request $request, ProductListingResult $result): void {
                $result->setAvailableSortings(new ProductSortingCollection());
            },
        );

        $fallbackResponse = new ProductSearchRouteResponse(new ProductListingResult(
            'product',
            0,
            new ProductCollection(),
            null,
            new Criteria(),
            $context,
        ));
        $decorated = $this->createMock(AbstractProductSearchRoute::class);
        $decorated->expects($fallbackEnabled ? self::once() : self::never())
            ->method('load')->willReturn($fallbackResponse);

        $route = new ProductSearchRoute(
            $decorated,
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(ProductSearchBuilderInterface::class),
            $this->createMock(SalesChannelRepository::class),
            new CompositeListingProcessor([$processor]),
            $config,
            new NullLogger(),
            $this->createMock(SortingHandlerService::class),
            $this->createMock(Account\Provider::class),
            $this->createMock(ProductIdentifierResolver::class),
        );
        $routeResponse = $route->load($request, $salesChannelContext, new Criteria());

        self::assertSame($fallbackEnabled, $routeResponse === $fallbackResponse);
        $headers = $this->handle($request)->headers;
        self::assertSame($expectedSource, $headers->get('X-Nosto-Listing-Source'));
        self::assertSame($expectedOutcome, $headers->get('X-Nosto-Listing-Outcome'));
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
