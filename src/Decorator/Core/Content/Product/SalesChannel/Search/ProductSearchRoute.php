<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Decorator\Core\Content\Product\SalesChannel\Search;

use Exception;
use Nosto\Model\Analytics\AnalyticsSearchMetadataForGraphql;
use Nosto\NostoIntegration\Enums\ProductIdentifierOptions;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Nosto\NostoIntegration\Search\ProductIdentifierResolver;
use Nosto\NostoIntegration\Search\Request\Handler\SortHandlers\RecommendationSortingHandler;
use Nosto\NostoIntegration\Search\Request\Handler\SortingHandlerService;
use Nosto\NostoIntegration\Traits\SearchResultHelper;
use Nosto\NostoIntegration\Utils\SearchHelper;
use Nosto\Operation\Search\AnalyticsSearchTrackingGraphql;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\Events\ProductSearchResultEvent;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\ProductEvents;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\CompositeListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\Search\AbstractProductSearchRoute;
use Shopware\Core\Content\Product\SalesChannel\Search\ProductSearchRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Search\ResolvedCriteriaProductSearchRoute;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchBuilderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @see \Shopware\Core\Content\Product\SalesChannel\Search\ProductSearchRoute
 */
class ProductSearchRoute extends AbstractProductSearchRoute
{
    use SearchResultHelper;

    public function __construct(
        private readonly AbstractProductSearchRoute $decorated,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ProductSearchBuilderInterface $searchBuilder,
        private readonly SalesChannelRepository $salesChannelProductRepository,
        private readonly CompositeListingProcessor $listingProcessor,
        private readonly ConfigProvider $configProvider,
        private readonly LoggerInterface $logger,
        private readonly SortingHandlerService $sortingHandlerService,
        private readonly Account\Provider $accountProvider,
        private readonly ProductIdentifierResolver $productIdentifierResolver,
    ) {
    }

    public function getDecorated(): AbstractProductSearchRoute
    {
        return $this->decorated;
    }

    public function load(
        Request $request,
        SalesChannelContext $context,
        Criteria $criteria,
    ): ProductSearchRouteResponse {
        ListingDiagnostics::initialize($request, $this->configProvider, $context);
        $listingStart = ListingDiagnostics::isEnabled($request) ? hrtime(true) : null;
        $originalRequest = Request::create(
            $request->getUri(),
            $request->getMethod(),
            $request->request->all(),
            $request->cookies->all(),
            $request->files->all(),
            $request->server->all(),
            $request->getContent(),
        );
        $query = $request->query->get('search');
        $originalContext = null;
        $originalCriteria = null;

        try {
            if (!SearchHelper::shouldHandleRequest($context, $this->configProvider, false, $request)) {
                ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'shopware-native');
                $criteria->setTerm($query);
                return $this->decorated->load($request, $context, $criteria);
            }

            $originalContext = clone $context;
            $originalCriteria = clone $criteria;
            $originalCriteria->setTerm($query);

            if (!$request->get('search')) {
                throw RoutingException::missingRequestParameter('search');
            }

            $context->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

            $criteria->addFilter(
                new ProductAvailableFilter(
                    $context->getSalesChannel()->getId(),
                    ProductVisibilityDefinition::VISIBILITY_SEARCH,
                ),
            );
            $criteria->addAssociation('options.group');

            $this->searchBuilder->build($request, $criteria, $context);

            $this->listingProcessor->prepare($request, $criteria, $context);

            $result = $this->fetchProductsById($criteria, $context, $query, $request);
            ListingDiagnostics::recordLoadedProducts($request, $result->count());

            $productListing = ProductListingResult::createFrom($result);
            $productListing->addCurrentFilter('search', $query);

            $this->sendImpressionAnalytics($context, $productListing, $request);

            if (!$result->getElements()
                && $this->configProvider->isEnabledFallbackMechanism(
                    $context->getSalesChannelId(),
                    $context->getLanguageId(),
                )
            ) {
                ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'shopware-fallback');
                return $this->decorated->load($originalRequest, $originalContext, $originalCriteria);
            }

            $this->listingProcessor->process($request, $productListing, $context);

            $sort = $this->sortingHandlerService->getDefaultSortingKey(
                'core.listing.defaultSearchResultSorting',
                $context,
            ) ?: $this->sortingHandlerService->getDefaultSortingKey(
                'core.listing.defaultSorting',
                $context,
            );

            $sortingPriority = $this->sortingHandlerService->getNostoSortingPriority($context);
            if ($sort === RecommendationSortingHandler::MERCHANDISING_SORTING_KEY) {
                $productListing->getAvailableSortings()->removeByKey(
                    ResolvedCriteriaProductSearchRoute::DEFAULT_SEARCH_SORT,
                );
            } elseif ($sort === ResolvedCriteriaProductSearchRoute::DEFAULT_SEARCH_SORT) {
                $productListing->getAvailableSortings()->removeByKey(
                    RecommendationSortingHandler::MERCHANDISING_SORTING_KEY,
                );
            } elseif (!is_null($sortingPriority) && $sortingPriority >= 0) {
                $productListing->getAvailableSortings()->removeByKey(
                    ResolvedCriteriaProductSearchRoute::DEFAULT_SEARCH_SORT,
                );
            } else {
                $productListing->getAvailableSortings()->removeByKey(
                    RecommendationSortingHandler::MERCHANDISING_SORTING_KEY,
                );
            }

            $this->eventDispatcher->dispatch(
                new ProductSearchResultEvent($request, $productListing, $context),
                ProductEvents::PRODUCT_SEARCH_RESULT,
            );

            ListingDiagnostics::recordSource(
                $request,
                ListingDiagnostics::LISTING_SOURCE,
                $productListing->count() ? 'nosto' : 'nosto-empty',
            );
            return new ProductSearchRouteResponse($productListing);
        } catch (RoutingException $e) {
            ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'shopware-fallback');
            $this->logger->error('Routing exception occurred: ' . $e->getMessage());
            return $this->decorated->load(
                $originalRequest,
                $originalContext ?? $context,
                $originalCriteria ?? $criteria,
            );
        } catch (Exception $e) {
            ListingDiagnostics::recordSource($request, ListingDiagnostics::LISTING_SOURCE, 'shopware-fallback');
            $this->logger->error('An unexpected error occurred: ' . $e->getMessage());
            return $this->decorated->load(
                $originalRequest,
                $originalContext ?? $context,
                $originalCriteria ?? $criteria,
            );
        } finally {
            if ($listingStart !== null) {
                ListingDiagnostics::recordInterval($request, 'listing', $listingStart, hrtime(true));
            }
        }
    }

    private function sendImpressionAnalytics(
        SalesChannelContext $context,
        ProductListingResult $productListing,
        Request $request,
    ): void {
        try {
            if ($context->getContext()->getExtension('nostoRedirect')) {
                return;
            }
            $merchantId = $this->configProvider->getAccountId($context->getSalesChannelId(), $context->getLanguageId());
            $appToken = $this->configProvider->getAppToken(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            if (!$appToken) {
                throw new Exception('No app token found for the current sales channel and language.');
            }

            $productIdentifier = $this->configProvider->getProductIdentifier(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            $productIds = array_map(
                fn (ProductEntity $product) => $productIdentifier === ProductIdentifierOptions::PRODUCT_NUMBER ? $product->getProductNumber() : $product->getId(),
                array_values($productListing->getElements()),
            );
            //php changes the . to _ in the cookie
            $sessionId = $request->cookies->get("2c_cId");
            if (!$sessionId) {
                return;
            }
            $userAgent = $request->headers->get('User-Agent');
            $account = $this->accountProvider->get(
                $context->getContext(),
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            if (!$account) {
                throw new Exception('No Nosto account found for the current sales channel and language.');
            }
            $tracker = new AnalyticsSearchTrackingGraphql(
                $merchantId,
                $sessionId,
                $userAgent,
                $appToken,
                $account->getNostoAccount(),
                $request->getHost(),
            );
            $page = $productListing->getPage();
            $resultId = vsprintf('%s%s%s%s-%s%s-%s%s-%s%s-%s%s%s%s%s%s', str_split(Uuid::randomHex(), 2));
            $searchType = $request->attributes->get('nostoSearchType');
            $searchTypeReason = $request->attributes->get('nostoSearchTypeReason');
            $metadata = new AnalyticsSearchMetadataForGraphql(
                $request->get('search') ?? null,
                $resultId,
                //organic
                true,
                //autoCorrect
                true,
                //autoComplete
                false,
                //keyword
                false,
                //sorted
                $request->get('order') != null,
                //hasResults
                $productListing->count() > 0,
                //refined
                false,
                $searchType,
                $searchTypeReason,
            );
            //we need to know about the resultId that was used in the impression for the click analytic
            $productListing->setExtensions(array_merge(
                $productListing->getExtensions(),
                [
                    'nosto_result_id' => $resultId,
                    'nosto_search_type' => $searchType,
                    'nosto_search_type_reason' => $searchTypeReason,
                ],
            ));
            $tracker->impression($metadata, $productIds, $page, SearchHelper::getABTestsFromCookie($request));
        } catch (\Throwable $e) {
            //@ToDo maybe send the the error to the nosto
            //Just log the error and proceed
            $this->logger->error('Unable to send search impression analytics due to:' . $e->getMessage());
        }
    }

    private function fetchProductsById(
        Criteria $criteria,
        SalesChannelContext $salesChannelContext,
        ?string $query,
        Request $request,
    ): EntitySearchResult {
        if (empty($criteria->getIds())) {
            return $this->createEmptySearchResult($criteria, $salesChannelContext->getContext());
        }

        if ($query !== null && count($criteria->getIds()) === 1) {
            $productId = $this->configProvider->isIndexedProductIdentifierSearchEnabled(
                $salesChannelContext->getSalesChannelId(),
                $salesChannelContext->getLanguageId(),
            )
                ? $this->productIdentifierResolver->resolveFromKeywordIndex($query, $salesChannelContext)
                : $this->productIdentifierResolver->resolveFromProductFields($query, $salesChannelContext);
            if ($productId !== null) {
                $criteria->setIds([$productId]);
            }
        }

        return ListingDiagnostics::measure(
            $request,
            'hydration',
            fn () => $this->fetchProducts($criteria, $salesChannelContext),
        );
    }
}
