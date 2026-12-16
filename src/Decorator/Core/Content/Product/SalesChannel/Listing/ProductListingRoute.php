<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Decorator\Core\Content\Product\SalesChannel\Listing;

use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Nosto\NostoIntegration\Struct\CategoryImpression;
use Nosto\NostoIntegration\Traits\SearchResultHelper;
use Nosto\NostoIntegration\Utils\NostoCriteriaFactory;
use Nosto\NostoIntegration\Utils\SearchHelper;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\Listing\AbstractProductListingRoute;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

class ProductListingRoute extends AbstractProductListingRoute
{
    use SearchResultHelper;

    public function __construct(
        private readonly AbstractProductListingRoute $decorated,
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly EntityRepository $categoryRepository,
        private readonly ProductStreamBuilderInterface $productStreamBuilder,
        private readonly ConfigProvider $configProvider,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getDecorated(): AbstractProductListingRoute
    {
        return $this->decorated;
    }

    public function load(
        string $categoryId,
        Request $request,
        SalesChannelContext $context,
        Criteria $criteria,
    ): ProductListingRouteResponse {
        ListingDiagnostics::initialize($request, $this->configProvider, $context);
        $originalRequest = Request::create(
            $request->getUri(),
            $request->getMethod(),
            $request->request->all(),
            $request->cookies->all(),
            $request->files->all(),
            $request->server->all(),
            $request->getContent(),
        );
        // What Shopware's listing is loaded with when Nosto does not handle the request.
        $fallbackRequest = $originalRequest;
        $fallbackContext = $context;
        $fallbackCriteria = $criteria;

        try {
            $shouldHandleRequest = SearchHelper::shouldHandleRequest($context, $this->configProvider, true, $request);

            $isDefaultCategory = $categoryId === $context->getSalesChannel()->getNavigationCategoryId();
            if (!$shouldHandleRequest || $isDefaultCategory || !$this->isRouteSupported($request)) {
                SearchHelper::disableNostoWhenEnabled($context);
                $fallbackRequest = $request;
            } else {
                $fallbackContext = clone $context;
                $fallbackCriteria = clone $criteria;

                $response = $this->loadFromNosto($categoryId, $request, $context, $criteria);
                if ($response !== null) {
                    return $response;
                }
            }
        } catch (RoutingException $e) {
            $this->logger->error('Routing exception occurred: ' . $e->getMessage());
        } catch (\Throwable $e) {
            // \Throwable, so PHP errors (e.g. a TypeError) also fall back to the Shopware listing instead of a 500.
            $this->logger->error('An unexpected error occurred: ' . $e->getMessage());
        }

        // Outside the try: errors of Shopware's own listing (e.g. an unknown category) reach the caller, instead of
        // being logged as Nosto errors and loading Shopware's listing a second time.
        $source = $fallbackRequest === $request ? 'shopware-native' : 'shopware-fallback';
        ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, $source);

        return $this->decorated->load($categoryId, $fallbackRequest, $fallbackContext, $fallbackCriteria);
    }

    /**
     * Returns null when Shopware's listing should handle the request.
     */
    private function loadFromNosto(
        string $categoryId,
        Request $request,
        SalesChannelContext $context,
        Criteria $criteria,
    ): ?ProductListingRouteResponse {
        $criteria->addFilter(
            new ProductAvailableFilter(
                $context->getSalesChannel()->getId(),
                ProductVisibilityDefinition::VISIBILITY_ALL,
            ),
        );
        $categoryCriteria = NostoCriteriaFactory::createWithIds([$categoryId]);
        $categoryCriteria->addAssociation('seoUrls');
        $criteria->addAssociation('options.group');

        $category = $this->categoryRepository->search(
            $categoryCriteria,
            $context->getContext(),
        )->first();
        if (!$category instanceof CategoryEntity) {
            // Unknown or inaccessible category: Shopware's listing handles it (e.g. with a 404).
            return null;
        }

        $streamId = $this->extendCriteria($context, $criteria, $category);

        // The listing processors (prepare/process) and ProductListingResultEvent are run by Shopware's
        // ResolveCriteriaProductListingRoute, which wraps this decorator. Running them here as well
        // would process every listing twice.
        $result = $this->fetchProductsById($criteria, $context, $request);
        ListingDiagnostics::recordLoadedProducts($request, $result->count());
        $productListing = ProductListingResult::createFrom($result);

        if (!$productListing->getElements()
            && $this->configProvider->isEnabledFallbackMechanism(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            )
        ) {
            return null;
        }

        $productListing->addCurrentFilter('navigationId', $categoryId);
        $productListing->setStreamId($streamId);
        $page = $this->getNostoResultPage($criteria, $request);
        $productListing->setPage($page);

        // Sent by CategoryImpressionSubscriber once the outer route has dispatched ProductListingResultEvent, so
        // subscribers that change the products run first.
        $productListing->addExtension(
            CategoryImpression::EXTENSION_NAME,
            CategoryImpression::fromListing($productListing, $category, $page),
        );

        ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'nosto');

        return new ProductListingRouteResponse($productListing);
    }

    private function isRouteSupported(Request $request): bool
    {
        // Nosto should never trigger on home page, even if there are categories that would allow it.
        if ($this->isHomePage($request)) {
            return false;
        }

        // In case request came from the home page, Nosto should not trigger on those.
        return !$this->isRequestFromHomePage($request);
    }

    private function isHomePage(Request $request): bool
    {
        return $request->getPathInfo() === '/';
    }

    private function isRequestFromHomePage(Request $request): bool
    {
        if (!$request->isXmlHttpRequest()) {
            return false;
        }

        $referer = $request->headers->get('referer');
        if (!$referer || !is_string($referer)) {
            return false;
        }

        $refererPath = parse_url($request->headers->get('referer'), PHP_URL_PATH);
        $path = ltrim($refererPath, $request->getBasePath());

        return $path === '' || $path === '/';
    }

    private function extendCriteria(
        SalesChannelContext $salesChannelContext,
        Criteria $criteria,
        CategoryEntity $category,
    ): ?string {
        $supportsProductStreams = defined(
            '\Shopware\Core\Content\Category\CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT_STREAM',
        );
        $isProductStream = $supportsProductStreams &&
            $category->getProductAssignmentType() === CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT_STREAM;
        if ($isProductStream && $category->getProductStreamId() !== null) {
            $filters = $this->productStreamBuilder->buildFilters(
                $category->getProductStreamId(),
                $salesChannelContext->getContext(),
            );

            $criteria->addFilter(...$filters);

            return $category->getProductStreamId();
        }

        $criteria->addFilter(
            new EqualsFilter('product.categoriesRo.id', $category->getId()),
        );

        return null;
    }

    private function fetchProductsById(
        Criteria $criteria,
        SalesChannelContext $salesChannelContext,
        Request $request,
    ): EntitySearchResult {
        if (empty($criteria->getIds())) {
            return $this->createEmptySearchResult($criteria, $salesChannelContext->getContext());
        }

        return ListingDiagnostics::measure(
            $request,
            'hydration',
            fn () => $this->fetchProducts($criteria, $salesChannelContext),
        );
    }
}
