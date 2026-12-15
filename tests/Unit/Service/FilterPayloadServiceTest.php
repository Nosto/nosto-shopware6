<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Service;

use Nosto\NostoIntegration\Decorator\Storefront\Framework\Cookie\NostoCookieProvider;
use Nosto\NostoIntegration\Service\FilterPayloadService;
use Nosto\NostoIntegration\Service\FilterPayloadStore;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

final class FilterPayloadServiceTest extends TestCase
{
    public function testOnlyRestoresAnInitialPayloadForTheSameListingContext(): void
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn('sales-channel');
        $context->method('getLanguageId')->willReturn('language');
        $context->method('getCurrencyId')->willReturn('currency');

        $initialRequest = Request::create('/search?search=shoes');
        $store = $this->createMock(FilterPayloadStore::class);
        $service = new FilterPayloadService($store);
        $service->markInitialFilterContext($initialRequest, $context);
        $contextHash = $initialRequest->attributes->get(FilterPayloadService::INITIAL_FILTER_CONTEXT_ATTRIBUTE);

        $matchingRequest = Request::create('/widgets/search/filter?search=shoes');
        $matchingRequest->cookies->set(
            NostoCookieProvider::NOSTO_FILTERS_CONTEXT_KEY,
            json_encode([$contextHash => 'token'], JSON_THROW_ON_ERROR),
        );
        $matchingRequest->cookies->set(NostoCookieProvider::NOSTO_FILTERS_KEY, 'token');
        $store->expects(self::once())->method('fetch')->with('token')->willReturn('payload');

        self::assertSame('payload', $service->resolveInitialFilterPayload($matchingRequest, $context));

        $differentRequest = Request::create('/widgets/search/filter?search=shirts');
        $differentRequest->cookies->set(
            NostoCookieProvider::NOSTO_FILTERS_CONTEXT_KEY,
            json_encode([$contextHash => 'token'], JSON_THROW_ON_ERROR),
        );
        $differentRequest->cookies->set(NostoCookieProvider::NOSTO_FILTERS_KEY, 'token');

        self::assertNull($service->resolveInitialFilterPayload($differentRequest, $context));
    }
}
