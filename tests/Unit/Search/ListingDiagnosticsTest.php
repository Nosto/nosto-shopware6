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

    public function testOverlappingStagesCountEachIntervalOnce(): void
    {
        $request = new Request();
        $this->enableDiagnostics($request);
        ListingDiagnostics::recordInterval($request, 'cm', 1_020_000_000, 1_040_000_000);
        ListingDiagnostics::recordInterval($request, 'hydration', 1_035_000_000, 1_050_000_000);
        ListingDiagnostics::recordInterval($request, 'analytics', 1_065_000_000, 1_080_000_000);

        self::assertSame([
            'cm' => 20.0,
            'hydration' => 10.0,
            'analytics' => 15.0,
        ], ListingDiagnostics::requestTimings($request));
    }

    public function testListingOutcomeUsesNostoHitsEvenWhenShopwareLoadsNoProducts(): void
    {
        $request = new Request();
        $this->enableDiagnostics($request);
        ListingDiagnostics::recordProductHits($request, new SearchResult((object) [
            'products' => (object) [
                'hits' => [(object) [
                    'productId' => '1',
                ]],
            ],
        ]), isListingResponse: true);
        ListingDiagnostics::recordLoadedProducts($request, 0);

        self::assertSame('nosto-success', $request->attributes->get(ListingDiagnostics::LISTING_OUTCOME));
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
