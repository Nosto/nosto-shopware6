<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Traits;

use Nosto\NostoIntegration\Struct\Pagination;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

trait SearchResultHelper
{
    protected function createEmptySearchResult(Criteria $criteria, Context $context): EntitySearchResult
    {
        // Return an empty response, as Shopware would search for all products if no explicit
        // product ids are submitted.
        return new EntitySearchResult(
            ProductEntity::class,
            0,
            new EntityCollection(),
            new AggregationResultCollection(),
            $criteria,
            $context,
        );
    }

    protected function fetchProducts(
        Criteria $criteria,
        SalesChannelContext $salesChannelContext,
    ): EntitySearchResult {
        $result = $this->salesChannelProductRepository->search(
            $this->cleanDatabaseCriteria($criteria),
            $salesChannelContext,
        );

        return $this->applyNostoTotal($this->fixResultOrder($result, $criteria), $criteria);
    }

    /**
     * The database lookup above is filtered to only the product ids Nosto returned for the
     * current page, so its own total reflects just how many of those ids matched (at most the
     * page size), not the real total for the query. The real total is stashed on the criteria
     * by AbstractRequestHandler::setPagination(). Without this, Shopware's own pagination
     * bounds check (PagingListingProcessor) sees a total capped at page size and treats every
     * page beyond the first as out of range.
     */
    private function applyNostoTotal(EntitySearchResult $result, Criteria $criteria): EntitySearchResult
    {
        $pagination = $criteria->getExtension('nostoPagination');
        if (!$pagination instanceof Pagination || ($total = $pagination->getTotal()) === null) {
            return $result;
        }

        $resultCriteria = $result->getCriteria();
        $limit = $pagination->getLimit();
        $visibleCount = $result->count();
        // The Shopware count is complete when all Nosto hits fit on the first page.
        if ($pagination->getOffset() === 0 && $limit !== null && $total <= $limit && $total !== $visibleCount) {
            $total = $visibleCount;
            $resultCriteria = clone $resultCriteria;
            $resultCriteria->addExtension('nostoPagination', new Pagination(
                $limit,
                $pagination->getOffset(),
                $total,
            ));
        }

        return new EntitySearchResult(
            $result->getEntity(),
            $total,
            $result->getEntities(),
            $result->getAggregations(),
            $resultCriteria,
            $result->getContext(),
        );
    }

    /**
     * When search results are fetched from the database, we don't want to have any filters or limits.
     * All the filtering/limiting is already done within the API. We need the extensions and the associations.
     */
    private function cleanDatabaseCriteria(Criteria $criteria): Criteria
    {
        $productCriteria = clone $criteria;
        $productCriteria->setOffset(0);
        $productCriteria->resetQueries();
        $productCriteria->resetFilters();
        $productCriteria->resetSorting();
        $productCriteria->resetAggregations();
        $productCriteria->setTerm('');

        return $productCriteria;
    }

    /**
     * When search results are fetched from the database, the ordering of the products is based on the
     * database structure, which is not what we want. We manually re-order them by the ID, so the
     * ordering matches the result that the Nosto API returned.
     */
    private function fixResultOrder(EntitySearchResult $result, Criteria $criteria): EntitySearchResult
    {
        if (!$result->count()) {
            return $result;
        }

        $sortedElements = $this->sortElementsByIdArray($result->getElements(), $criteria->getIds());
        $result->clear();

        foreach ($sortedElements as $element) {
            $result->add($element);
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function sortElementsByIdArray(array $elements, array $ids): array
    {
        $sorted = [];

        foreach ($ids as $id) {
            if (is_array($id)) {
                $id = implode('-', $id);
            }

            if (array_key_exists($id, $elements)) {
                $sorted[$id] = $elements[$id];
            }
        }

        return $sorted;
    }

    /**
     * The page of the results Nosto returned, from the offset and limit of the Nosto request
     * (stored by AbstractRequestHandler::setPagination()). The listing processors set the page on the
     * result only after the Nosto route has returned, so it is not available from the result yet.
     */
    protected function getNostoResultPage(Criteria $criteria, Request $request): int
    {
        $pagination = $criteria->getExtension('nostoPagination');
        if ($pagination instanceof Pagination
            && $pagination->getOffset() !== null
            && $pagination->getLimit() !== null
            && $pagination->getLimit() > 0
        ) {
            return intdiv($pagination->getOffset(), $pagination->getLimit()) + 1;
        }

        return $this->getPage($request);
    }

    /**
     * The available sortings are set on the result by the core sorting processor, which runs in the outer
     * Resolve(d)Criteria route after the Nosto route returns. It copies them from the result criteria's
     * "sortings" extension, so the sorting is removed there.
     */
    protected function removeAvailableSorting(ProductListingResult $productListing, string $key): void
    {
        $sortings = $productListing->getCriteria()->getExtension('sortings');
        if ($sortings instanceof ProductSortingCollection) {
            $sortings->removeByKey($key);
        }
    }

    /**
     * For two sortings that return the same products in the same order: when the request is sorted by one of them
     * (e.g. an old link) but only the other is offered, the request is treated as sorted by the offered one. The core
     * sorting processor, which runs after the Nosto route returns, then selects it instead of falling back to the
     * listing default.
     */
    protected function replaceRequestedSorting(
        Request $request,
        ProductListingResult $productListing,
        string $key,
        string $equivalentKey,
    ): void {
        $sortings = $productListing->getCriteria()->getExtension('sortings');
        if (!$sortings instanceof ProductSortingCollection) {
            return;
        }

        $isKeyOffered = $sortings->getByKey($key) !== null;
        $isEquivalentKeyOffered = $sortings->getByKey($equivalentKey) !== null;
        if ($isKeyOffered === $isEquivalentKeyOffered) {
            // Both offered: nothing to replace. Neither offered: nothing to replace it with.
            return;
        }

        $offeredKey = $isKeyOffered ? $key : $equivalentKey;
        $removedKey = $isKeyOffered ? $equivalentKey : $key;

        // The bags the core processor reads "order" from, in its order (attributes: deprecated in Shopware 6.7).
        // all() instead of get(): get() throws for an array value.
        foreach ([$request->attributes, $request->query, $request->request] as $parameters) {
            if (($parameters->all()['order'] ?? null) === $removedKey) {
                $parameters->set('order', $offeredKey);
            }
        }
    }

    private function getPage(Request $request): int
    {
        $page = $request->query->getInt('p', 1);

        if ($request->isMethod(Request::METHOD_POST)) {
            $page = $request->request->getInt('p', $page);
        }

        return $page <= 0 ? 1 : $page;
    }

    public function getOffset(Request $request, ?int $limit = null): float|int
    {
        if (!$limit) {
            $limit = Pagination::DEFAULT_LIMIT;
        }

        $page = $this->getPage($request);

        return ($page - 1) * $limit;
    }
}
