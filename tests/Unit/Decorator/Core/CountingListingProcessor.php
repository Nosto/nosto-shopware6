<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Decorator\Core;

use Nosto\NostoIntegration\Struct\Pagination;
use Shopware\Core\Content\Product\ProductException;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\AbstractListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingCollection;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Stands in for the processors in Shopware's CompositeListingProcessor and counts how often they run.
 * prepare() sets product ids and the "nostoPagination" extension like NostoListingProcessor does and adds the
 * "sortings" criteria extension and, without an "order", stores the default (search) sorting as "order" like
 * SortingListingProcessor. process() copies that extension to the result and sets the current sorting like
 * SortingListingProcessor: the "order" sorting if it is available, otherwise the listing default sorting looked up by
 * id, and throws for a non-string "order". It also sets the page from "p" like PagingListingProcessor.
 *
 * Sorting ids are Uuid::fromStringToHex(key), see self::sortingId(). The defaults are given as keys, so a
 * "core.listing.defaultSorting" config value stored as a key (which Shopware's id lookup misses) can't be expressed.
 * Unlike SortingListingProcessor, prepare() adds no DAL sorting to the criteria.
 */
final class CountingListingProcessor extends AbstractListingProcessor
{
    public int $prepareCalls = 0;

    public int $processCalls = 0;

    /**
     * @param list<string> $productIds
     * @param list<string> $sortingKeys
     */
    public function __construct(
        private readonly array $productIds = [],
        private readonly array $sortingKeys = [],
        private readonly ?Pagination $nostoPagination = null,
        private readonly string $defaultSorting = 'name-asc',
        private readonly ?string $defaultSearchSorting = null,
    ) {
    }

    public static function sortingId(string $key): string
    {
        return Uuid::fromStringToHex($key);
    }

    public function getDecorated(): AbstractListingProcessor
    {
        throw new DecorationPatternException(self::class);
    }

    public function prepare(Request $request, Criteria $criteria, SalesChannelContext $context): void
    {
        ++$this->prepareCalls;

        if ($this->productIds !== []) {
            $criteria->setIds($this->productIds);
        }
        if ($this->nostoPagination !== null) {
            $criteria->addExtension('nostoPagination', $this->nostoPagination);
        }

        $sortings = $criteria->getExtension('sortings');
        $sortings = $sortings instanceof ProductSortingCollection ? $sortings : new ProductSortingCollection();
        foreach ($this->sortingKeys as $key) {
            $sorting = new ProductSortingEntity();
            $sorting->setId(self::sortingId($key));
            $sorting->setKey($key);
            $sortings->add($sorting);
        }
        $criteria->addExtension('sortings', $sortings);

        if (!$this->getParam($request, 'order')) {
            $isSearch = (bool) $this->getParam($request, 'search');
            $request->request->set(
                'order',
                $isSearch ? $this->defaultSearchSorting ?? $this->defaultSorting : $this->defaultSorting,
            );
        }
    }

    public function process(Request $request, ProductListingResult $result, SalesChannelContext $context): void
    {
        ++$this->processCalls;

        $sortings = $result->getCriteria()->getExtension('sortings');
        $sortings = $sortings instanceof ProductSortingCollection ? $sortings : new ProductSortingCollection();
        $result->setAvailableSortings($sortings);
        $order = $this->getParam($request, 'order');
        if (!is_string($order)) {
            throw ProductException::sortingNotFoundException('');
        }
        $current = $sortings->getByKey($order) ?? $sortings->get(self::sortingId($this->defaultSorting));
        if ($current !== null) {
            $result->setSorting($current->getKey());
        }

        $page = $request->query->has('p') ? $request->query->getInt('p') : $request->request->getInt('p');
        if ($page > 0) {
            $result->setPage($page);
        }
    }

    /**
     * Reads like RequestParamHelper::get(): the first bag that has the parameter wins, even with an empty value
     */
    private function getParam(Request $request, string $name): mixed
    {
        foreach ([$request->attributes, $request->query, $request->request] as $parameters) {
            if ($parameters->has($name)) {
                return $parameters->all()[$name];
            }
        }

        return null;
    }
}
