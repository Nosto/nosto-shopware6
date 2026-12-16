<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Service;

use Nosto\NostoIntegration\Decorator\Storefront\Framework\Cookie\NostoCookieProvider;
use Nosto\NostoIntegration\Search\Request\FacetResponseCache;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

class FilterPayloadService
{
    public const INITIAL_FILTER_CONTEXT_ATTRIBUTE = 'nostoInitialFilterContext';

    public function __construct(
        private readonly FilterPayloadStore $filterPayloadStore,
    ) {
    }

    public function resolveCookiePayload(Request $request, string $cookieName): ?string
    {
        $cookieValue = $request->cookies->get($cookieName);
        if (!$cookieValue) {
            return null;
        }

        return $this->filterPayloadStore->fetch($cookieValue);
    }

    /**
     * The initial facet payload is a single host-wide cookie. Only reuse it when it belongs to
     * the same listing context; otherwise another tab can leak its facets into this response.
     */
    public function resolveInitialFilterPayload(Request $request, SalesChannelContext $context): ?string
    {
        $expectedContext = $this->getInitialFilterContext($request, $context);
        $contexts = json_decode(
            (string) $request->cookies->get(NostoCookieProvider::NOSTO_FILTERS_CONTEXT_KEY),
            true,
        );
        $token = is_array($contexts) ? $contexts[$expectedContext] ?? null : null;
        if (!is_string($token)) {
            return null;
        }

        return $this->filterPayloadStore->fetch($token, FacetResponseCache::TTL_SECONDS);
    }

    public function markInitialFilterContext(Request $request, SalesChannelContext $context): void
    {
        $request->attributes->set(
            self::INITIAL_FILTER_CONTEXT_ATTRIBUTE,
            $this->getInitialFilterContext($request, $context),
        );
    }

    private function getInitialFilterContext(Request $request, SalesChannelContext $context): string
    {
        // Pagination and sorting do not affect facets. The remaining values identify the Nosto
        // search/navigation request and the sales-channel context that produced the response.
        return hash('sha256', json_encode([
            'type' => $request->get('navigationId') === null ? 'search' : 'navigation',
            'search' => $request->query->get('search'),
            'navigationId' => $request->get('navigationId'),
            'salesChannelId' => $context->getSalesChannelId(),
            'languageId' => $context->getLanguageId(),
            'currencyId' => $context->getCurrencyId(),
            'abTests' => $request->cookies->get('nosto_ab_tests'),
        ], JSON_THROW_ON_ERROR));
    }
}
