<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Traits;

use Nosto\NostoIntegration\Struct\Pagination;
use Nosto\NostoIntegration\Traits\SearchResultHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingCollection;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

final class SearchResultHelperTest extends TestCase
{
    #[DataProvider('searchResults')]
    public function testListingAndStorefrontPaginationTotals(
        int $nostoTotal,
        int $offset,
        bool $productIsVisible,
        int $expectedTotal,
    ): void {
        $productId = 'product-id';
        $limit = 2;
        $criteria = new Criteria(array_slice([$productId, 'other-product-id'], 0, $nostoTotal));
        $criteria->addExtension('nostoPagination', new Pagination($limit, $offset, $nostoTotal));
        $products = new ProductCollection();
        if ($productIsVisible) {
            $product = new ProductEntity();
            $product->setId($productId);
            $products->add($product);
        }

        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->method('search')->willReturnCallback(
            static fn (Criteria $databaseCriteria): EntitySearchResult => new EntitySearchResult(
                'product',
                $products->count(),
                $products,
                null,
                $databaseCriteria,
                Context::createDefaultContext(),
            ),
        );
        $helper = new class($repository) {
            use SearchResultHelper {
                fetchProducts as public;
            }

            public function __construct(
                private readonly SalesChannelRepository $salesChannelProductRepository,
            ) {
            }
        };

        $result = $helper->fetchProducts($criteria, $this->createMock(SalesChannelContext::class));

        self::assertSame($productIsVisible ? 1 : 0, $result->count());
        self::assertSame($expectedTotal, $result->getTotal());
        $pagination = $result->getCriteria()->getExtension('nostoPagination');
        self::assertInstanceOf(Pagination::class, $pagination);
        self::assertSame($expectedTotal, $pagination->getTotal());
        self::assertSame($offset, $pagination->getOffset());
        self::assertSame($limit, $pagination->getLimit());
    }

    /**
     * @return iterable<string, array{int, int, bool, int}>
     */
    public static function searchResults(): iterable
    {
        yield 'sole hit filtered out' => [1, 0, false, 0];
        yield 'sole hit visible' => [1, 0, true, 1];
        yield 'both hits filtered out' => [2, 0, false, 0];
        yield 'one of two hits remains' => [2, 0, true, 1];
        yield 'more hits may exist on later pages' => [3, 0, false, 3];
        yield 'empty page beyond the last hit' => [1, 2, false, 1];
    }

    /**
     * @return iterable<string, array{?Pagination, int}>
     */
    public static function nostoResultPages(): iterable
    {
        yield 'first page' => [new Pagination(24, 0, 100), 1];
        yield 'third page' => [new Pagination(24, 48, 100), 3];
        // Nosto's offset wins over the "p" request parameter (2 in every case)
        yield 'page fetched by Nosto differs from the request' => [new Pagination(10, 40, 100), 5];
        yield 'no Nosto pagination, page from the request' => [null, 2];
        yield 'zero limit, page from the request' => [new Pagination(0, 0, 100), 2];
    }

    #[DataProvider('nostoResultPages')]
    public function testNostoResultPage(?Pagination $pagination, int $expectedPage): void
    {
        $criteria = new Criteria();
        if ($pagination !== null) {
            $criteria->addExtension('nostoPagination', $pagination);
        }

        $page = $this->createHelper()->getNostoResultPage($criteria, Request::create('/search', 'GET', [
            'p' => 2,
        ]));

        self::assertSame($expectedPage, $page);
    }

    public function testRemoveAvailableSortingEditsTheSortingsTheProcessorCopies(): void
    {
        $sortings = new ProductSortingCollection();
        foreach (['name-asc', 'nosto-recommendation'] as $key) {
            $sorting = new ProductSortingEntity();
            $sorting->setId(md5($key));
            $sorting->setKey($key);
            $sortings->add($sorting);
        }
        $criteria = new Criteria();
        $criteria->addExtension('sortings', $sortings);
        $listing = new ProductListingResult(
            'product',
            0,
            new ProductCollection(),
            null,
            $criteria,
            Context::createDefaultContext(),
        );

        $this->createHelper()->removeAvailableSorting($listing, 'nosto-recommendation');

        self::assertNull($sortings->getByKey('nosto-recommendation'));
        self::assertNotNull($sortings->getByKey('name-asc'));
    }

    public function testRemoveAvailableSortingWithoutSortingsExtension(): void
    {
        $listing = new ProductListingResult(
            'product',
            0,
            new ProductCollection(),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        );

        $this->createHelper()->removeAvailableSorting($listing, 'nosto-recommendation');

        self::assertNull($listing->getCriteria()->getExtension('sortings'));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: string, 2: mixed, 3: mixed}>
     */
    public static function requestedSortings(): iterable
    {
        // offered sortings, request bag, requested order, expected order
        yield 'score removed, sorted by score' => [[
            'name-asc', 'nosto-recommendation'],
            'query',
            'score',
            'nosto-recommendation',
        ];
        yield 'merchandising removed, sorted by merchandising' => [[
            'name-asc', 'score'],
            'query',
            'nosto-recommendation',
            'score',
        ];
        yield 'sorted by score in the POST body' => [[
            'nosto-recommendation'],
            'request',
            'score',
            'nosto-recommendation',
        ];
        yield 'sorted by score in the attributes' => [[
            'nosto-recommendation'],
            'attributes',
            'score',
            'nosto-recommendation',
        ];
        yield 'sorted by another sorting' => [['name-asc', 'nosto-recommendation'], 'query', 'name-asc', 'name-asc'];
        yield 'sorted by the offered sorting' => [[
            'nosto-recommendation'],
            'query',
            'nosto-recommendation',
            'nosto-recommendation',
        ];
        yield 'both offered' => [['score', 'nosto-recommendation'], 'query', 'score', 'score'];
        yield 'neither offered' => [['name-asc'], 'query', 'score', 'score'];
        yield 'array value' => [['nosto-recommendation'], 'query', ['score'], ['score']];
    }

    /**
     * @param list<string> $offeredKeys
     */
    #[DataProvider('requestedSortings')]
    public function testReplaceRequestedSorting(
        array $offeredKeys,
        string $bag,
        mixed $order,
        mixed $expectedOrder,
    ): void {
        $sortings = new ProductSortingCollection();
        foreach ($offeredKeys as $key) {
            $sorting = new ProductSortingEntity();
            $sorting->setId(md5($key));
            $sorting->setKey($key);
            $sortings->add($sorting);
        }
        $criteria = new Criteria();
        $criteria->addExtension('sortings', $sortings);
        $listing = new ProductListingResult(
            'product',
            0,
            new ProductCollection(),
            null,
            $criteria,
            Context::createDefaultContext(),
        );
        $request = new Request();
        $request->{$bag}->set('order', $order);

        $this->createHelper()->replaceRequestedSorting($request, $listing, 'score', 'nosto-recommendation');

        self::assertSame($expectedOrder, $request->{$bag}->all()['order']);
    }

    private function createHelper(): object
    {
        return new class() {
            use SearchResultHelper {
                getNostoResultPage as public;
                removeAvailableSorting as public;
                replaceRequestedSorting as public;
            }
        };
    }
}
