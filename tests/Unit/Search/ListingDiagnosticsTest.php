<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Search;

use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Nosto\Result\Graphql\Search\SearchResult;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

final class ListingDiagnosticsTest extends TestCase
{
    public function testCountsHitsAndCountsDuplicateIdsWithoutChangingTheResponse(): void
    {
        $response = new SearchResult((object) [
            'products' => (object) [
                'total' => 61,
                'hits' => [
                    (object) [
                        'customFields' => [
                            (object) [
                                'key' => 'productid',
                                'value' => 'test-id',
                            ]],
                    ],
                    (object) [
                        'customFields' => [
                            (object) [
                                'key' => 'productid',
                                'value' => 'test-id',
                            ]],
                    ],
                    (object) [
                        'customFields' => [
                            (object) [
                                'key' => 'productid',
                                'value' => '',
                            ]],
                    ],
                    (object) [],
                ],
            ],
        ]);

        $request = new Request();
        $this->enableDiagnostics($request);
        ListingDiagnostics::recordProductHits($request, $response);

        self::assertSame([
            'hit_count' => 4,
            'hits_with_product_id' => 2,
        ], $request->attributes->get(ListingDiagnostics::PRODUCT_COUNTS));
        self::assertCount(4, $response->getProducts()->getHits());
    }

    public function testBreakdownDeductsNestedAndOverlappingIntervalsOnlyOnce(): void
    {
        $request = new Request();
        $this->enableDiagnostics($request);
        ListingDiagnostics::recordInterval($request, 'listing', 1_010_000_000, 1_060_000_000);
        ListingDiagnostics::recordInterval($request, 'listing', 1_025_000_000, 1_035_000_000);
        ListingDiagnostics::recordInterval($request, 'cm', 1_020_000_000, 1_040_000_000);
        ListingDiagnostics::recordInterval($request, 'hydration', 1_035_000_000, 1_050_000_000);
        ListingDiagnostics::recordInterval($request, 'twig', 1_065_000_000, 1_080_000_000);

        ListingDiagnostics::recordInterval($request, 'facet', 1_021_000_000, 1_025_000_000);
        ListingDiagnostics::recordInterval($request, 'search', 1_022_000_000, 1_024_000_000);

        self::assertSame([
            'facet' => 4.0,
            'cm' => 16.0,
            'hydration' => 10.0,
            'twig' => 15.0,
            'pre-listing' => 10.0,
            'listing' => 20.0,
            'post-twig' => 20.0,
            'unmeasured' => 5.0,
        ], ListingDiagnostics::requestTimings($request, 1_100_000_000, 100.0));
    }

    public function testFacetOnlyRequestHasNoListingOrTwigPhases(): void
    {
        $request = new Request();
        $this->enableDiagnostics($request);
        ListingDiagnostics::recordInterval($request, 'facet', 1_010_000_000, 1_040_000_000);

        self::assertSame([
            'facet' => 30.0,
            'unmeasured' => 70.0,
        ], ListingDiagnostics::requestTimings($request, 1_100_000_000, 100.0));
        self::assertSame([
            'facet' => 30.0,
        ], ListingDiagnostics::requestTimings($request, 1_100_000_000, null));
    }

    public function testCanCountAResponseWithoutProducts(): void
    {
        $request = new Request();
        $this->enableDiagnostics($request);
        ListingDiagnostics::recordProductHits($request, new SearchResult((object) [
            'redirect' => '/target',
        ]));

        self::assertSame([
            'hit_count' => 0,
            'hits_with_product_id' => 0,
        ], $request->attributes->get(ListingDiagnostics::PRODUCT_COUNTS));
    }

    private function enableDiagnostics(Request $request): void
    {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isEnabledListingDiagnosticsHeaders')->willReturn(true);
        ListingDiagnostics::initialize($request, $configProvider, $this->createMock(SalesChannelContext::class));
    }
}
