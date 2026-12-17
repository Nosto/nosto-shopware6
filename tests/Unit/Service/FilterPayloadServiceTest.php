<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Service;

use Nosto\NostoIntegration\Decorator\Storefront\Framework\Cookie\NostoCookieProvider;
use Nosto\NostoIntegration\Search\Request\FacetResponseCache;
use Nosto\NostoIntegration\Service\FilterPayloadService;
use Nosto\NostoIntegration\Service\FilterPayloadStore;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

final class FilterPayloadServiceTest extends TestCase
{
    public function testInitialFilterPayloadUsesFacetCacheTtl(): void
    {
        $filterPayloadStore = $this->createMock(FilterPayloadStore::class);
        $filterPayloadStore
            ->expects(self::once())
            ->method('fetch')
            ->with('token', FacetResponseCache::TTL_SECONDS)
            ->willReturn('payload');
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn('sales-channel-id');
        $context->method('getLanguageId')->willReturn('language-id');
        $context->method('getCurrencyId')->willReturn('currency-id');
        $request = Request::create('/search?search=shoes');
        $service = new FilterPayloadService($filterPayloadStore);

        $service->markInitialFilterContext($request, $context);
        $contextKey = $request->attributes->get(FilterPayloadService::INITIAL_FILTER_CONTEXT_ATTRIBUTE);
        $request->cookies->set(NostoCookieProvider::NOSTO_FILTERS_CONTEXT_KEY, json_encode([
            $contextKey => 'token',
        ], JSON_THROW_ON_ERROR));

        self::assertSame('payload', $service->resolveInitialFilterPayload($request, $context));
    }

    public function testInitialFilterPayloadUsesUpdatedAbTestsContext(): void
    {
        $filterPayloadStore = $this->createMock(FilterPayloadStore::class);
        $filterPayloadStore
            ->expects(self::once())
            ->method('fetch')
            ->with('token', FacetResponseCache::TTL_SECONDS)
            ->willReturn('payload');
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn('sales-channel-id');
        $context->method('getLanguageId')->willReturn('language-id');
        $context->method('getCurrencyId')->willReturn('currency-id');
        $request = Request::create('/search?search=shoes');
        $request->cookies->set('nosto_ab_tests', 'old-assignment');
        $service = new FilterPayloadService($filterPayloadStore);

        $service->markInitialFilterContext($request, $context);
        $initialContextKey = $request->attributes->get(FilterPayloadService::INITIAL_FILTER_CONTEXT_ATTRIBUTE);
        $service->updateInitialFilterContextAbTests($request, 'new-assignment');
        $updatedContextKey = $request->attributes->get(FilterPayloadService::INITIAL_FILTER_CONTEXT_ATTRIBUTE);
        $request->cookies->set('nosto_ab_tests', 'new-assignment');
        $request->cookies->set(NostoCookieProvider::NOSTO_FILTERS_CONTEXT_KEY, json_encode([
            $updatedContextKey => 'token',
        ], JSON_THROW_ON_ERROR));

        self::assertNotSame($initialContextKey, $updatedContextKey);
        self::assertSame('payload', $service->resolveInitialFilterPayload($request, $context));
    }
}
