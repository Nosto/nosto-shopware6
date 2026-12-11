<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Storefront;

use Nosto\NostoIntegration\NostoIntegration;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\Filter;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\LabelTextFilter;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\RangeSliderFilter;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\RatingFilter;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\Values\FilterValue;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\Values\FilterVisual;
use Nosto\NostoIntegration\Storefront\Theme\ThemeOverrideInspector;
use Nosto\NostoIntegration\Struct\Pagination;
use Nosto\NostoIntegration\Traits\SearchResultHelper;
use Nosto\NostoIntegration\Twig\Extension\NostoExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionNamedType;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Sorting\ProductSortingCollection;
use Shopware\Core\Framework\Adapter\Twig\Extension\InstanceOfExtension;
use Shopware\Core\Framework\Adapter\Twig\Extension\NodeExtension;
use Shopware\Core\Framework\Adapter\Twig\Extension\PhpSyntaxExtension;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\TemplateNamespaceHierarchyBuilderInterface;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\StatsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Twig\IconExtension;
use Shopware\Storefront\Storefront;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfiguration;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfigurationCollection;
use Shopware\Storefront\Theme\ThemeRuntimeConfig;
use Shopware\Storefront\Theme\ThemeRuntimeConfigService;
use Shopware\Storefront\Theme\Twig\ThemeInheritanceBuilder;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Renders Shopware's and Nosto's real templates below a small test theme, in the order Shopware itself builds.
 */
class ThemeTemplateOverrideTest extends TestCase
{
    private const COMPONENT = 'storefront/component/';

    private const LISTING = self::COMPONENT . 'product/listing.html.twig';

    private const PROPERTY_FILTER = self::COMPONENT . 'listing/filter/filter-property-select.html.twig';

    private const FILTER_PANEL = self::COMPONENT . 'listing/filter-panel.html.twig';

    private const NOSTO_FILTER_ITEMS = self::COMPONENT . 'listing/nosto-filter-items.html.twig';

    private const SIDEBAR_FILTER = 'storefront/element/cms-element-sidebar-filter.html.twig';

    /**
     * @param list<string>|null $views
     * @param list<string> $expected
     */
    #[DataProvider('provideTemplateOrders')]
    public function testTemplateOrder(?array $views, array $expected): void
    {
        self::assertSame($expected, array_keys($this->buildHierarchy($views)));
    }

    /**
     * @return iterable<string, array{0: list<string>|null, 1: list<string>}>
     */
    public static function provideTemplateOrders(): iterable
    {
        yield 'theme without views wins over Nosto, Nosto over other plugins' => [
            null,
            ['TestTheme', 'NostoIntegration', 'SomeApp', 'OtherApp', 'OtherPlugin', 'Storefront'],
        ];
        yield 'child theme wins over its parent theme, both over Nosto' => [
            ['@Storefront', '@Plugins', '@ParentTheme', '@TestTheme'],
            [
                'TestTheme',
                'ParentTheme',
                'NostoIntegration',
                'SomeApp',
                'OtherApp',
                'OtherPlugin',
                'Storefront',
            ],
        ];
        yield 'theme.json views order is respected' => [
            ['@Storefront', '@TestTheme', '@Plugins'],
            ['NostoIntegration', 'SomeApp', 'OtherApp', 'OtherPlugin', 'TestTheme', 'Storefront'],
        ];
        yield 'a theme can put Nosto back on top' => [
            ['@Storefront', '@Plugins', '@TestTheme', '@NostoIntegration'],
            ['NostoIntegration', 'TestTheme', 'SomeApp', 'OtherApp', 'OtherPlugin', 'Storefront'],
        ];
    }

    /**
     * The README lists the unusual versions as a limitation.
     */
    #[DataProvider('provideAppVersions')]
    public function testAppOrderDependsOnItsVersion(string $version, bool $nostoFirst): void
    {
        $order = array_keys($this->buildHierarchy(null, $version));

        self::assertSame(
            $nostoFirst,
            array_search('NostoIntegration', $order, true) < array_search('SomeApp', $order, true),
        );
    }

    /**
     * @return iterable<array{0: string, 1: bool}>
     */
    public static function provideAppVersions(): iterable
    {
        yield ['1.0.0', true];
        yield ['10.0.0', true];
        yield ['9998', true];
        yield ['v1.0', false];
        yield ['20250101', false];
    }

    public function testListingKeepsShopwareMarkupAndAddsTrackingData(): void
    {
        $html = $this->render(self::LISTING, $this->listingContext());

        self::assertStringContainsString('role="list"', $html);
        self::assertStringContainsString('product-id="product-1"', $html);
        self::assertStringContainsString('product-number="SW1"', $html);
        self::assertStringContainsString('data-source="search"', $html);
        self::assertStringContainsString('category-id="category-1"', $html);
        self::assertSame(2, substr_count($html, 'BOX'));
        self::assertSame(2, substr_count($html, ' nosto-analytics="true"'));
        // One click listener per page, so the element for the script must not be part of a product
        self::assertStringNotContainsString('data-nosto-analytics', $html);
    }

    public function testListingIgnoresTheCategoryInTheUrl(): void
    {
        $context = $this->listingContext();
        $context['app']['request']->attributes->remove('navigationId');
        $context['app']['request']->query->set('navigationId', 'from-url');

        $html = $this->render(self::LISTING, $context);

        self::assertSame(3, substr_count($html, 'category-id=""'));
        self::assertStringNotContainsString('from-url', $html);
    }

    #[DataProvider('provideRoutes')]
    public function testTrackingSourceDependsOnTheRoute(?string $route, string $source): void
    {
        $context = $this->listingContext();
        $context['app']['request']->attributes->set('_route', $route);

        $html = $this->render(self::LISTING, $context);

        // Each product box and the element in the listing row
        self::assertSame(3, substr_count($html, 'data-source="' . $source . '"'));
        self::assertMatchesRegularExpression(
            '/<div hidden data-nosto-listing="true"\s+data-source="' . $source . '"/',
            $html,
        );
    }

    /**
     * The request URL contains "search" for all of them. Error pages can have no route.
     *
     * @return iterable<array{0: string|null, 1: string}>
     */
    public static function provideRoutes(): iterable
    {
        yield ['frontend.search.page', 'search'];
        yield ['widgets.search.pagelet.v2', 'search'];
        yield ['frontend.navigation.page', 'category'];
        yield ['frontend.cms.navigation.page', 'category'];
        yield [null, 'category'];
    }

    public function testTrackingDataIsEscaped(): void
    {
        $context = $this->listingContext();
        $context['searchResult']->elements[0]['productNumber'] = '"><script>';

        self::assertStringNotContainsString('<script>', $this->render(self::LISTING, $context));
    }

    public function testListingHasNoTrackingDataWhenNostoIsDisabled(): void
    {
        $html = $this->render(self::LISTING, $this->listingContext(false));

        self::assertSame(2, substr_count($html, 'BOX'));
        self::assertStringNotContainsString('nosto-analytics', $html);
        // The element stays, so click tracking knows that Shopware handles the results after an AJAX update
        self::assertStringContainsString('<div hidden data-nosto-listing="true"></div>', $html);
        self::assertStringNotContainsString('data-source', $html);
    }

    /**
     * Nosto's total is already on the result, so Shopware's own pagination has to be enough.
     */
    public function testShopwarePaginationUsesTheResultTotal(): void
    {
        $context = $this->listingContext();
        $context['searchResult']->total = 60;

        $html = $this->render(self::LISTING, $context);

        self::assertStringContainsString('listing-pagination-top', $html);
        self::assertStringContainsString('listing-pagination-bottom', $html);
        self::assertStringContainsString('data-page="3"', $html);
        self::assertStringNotContainsString('data-page="4"', $html);
    }

    public function testNostoTotalReachesThePaginationOnLaterPages(): void
    {
        $products = [(new ProductEntity())->assign([
            'id' => 'product-1',
            '_uniqueIdentifier' => 'product-1',
            'productNumber' => 'SW1',
        ])];
        $criteria = (new Criteria(['product-1']))->setLimit(24)->setOffset(24);
        $criteria->addExtension('nostoPagination', new Pagination(24, 24, 60));

        $listing = ProductListingResult::createFrom($this->fetchProducts($products, $criteria));
        // Done by PagingListingProcessor in the shop
        $listing->setPage(2);
        $listing->setAvailableSortings(new ProductSortingCollection());
        $listing->setLimit(24);

        $html = $this->render(self::LISTING, [
            'searchResult' => $listing,
        ] + $this->listingContext());

        self::assertSame(60, $listing->getTotal());
        self::assertMatchesRegularExpression('/page-item active"[^>]*>\s*<a [^>]*data-page="2"/', $html);
        self::assertStringContainsString('data-page="3"', $html);
        self::assertStringNotContainsString('data-page="4"', $html);
    }

    public function testEmptyResultHasNoPagination(): void
    {
        $context = $this->listingContext();
        $context['searchResult']->total = 0;
        $context['searchResult']->elements = [];

        self::assertStringNotContainsString('<nav', $this->render(self::LISTING, $context));
    }

    public function testThemeCanOverrideListingBlocks(): void
    {
        $html = $this->render(self::LISTING, $this->listingContext(), [
            self::LISTING => '{% block element_product_listing_box %}<b>THEME</b>{{ parent() }}{% endblock %}'
                . '{% block element_product_listing_row %}<i>ROW</i>{{ parent() }}{% endblock %}',
        ]);

        self::assertSame(2, substr_count($html, '<b>THEME</b>'));
        self::assertSame(1, substr_count($html, '<i>ROW</i>'));
        self::assertStringContainsString('product-id="product-2"', $html);
    }

    public function testNostoFilterMarkup(): void
    {
        $html = $this->render(self::PROPERTY_FILTER, $this->nostoFilterContext());

        self::assertStringContainsString('id="facet-Red"', $html);
        self::assertStringContainsString('value="Red"', $html);
        self::assertStringContainsString('(3)', $html);
        self::assertStringContainsString('data-filter-name="Red"', $html);
    }

    public function testNostoFilterMarkupWithVisual(): void
    {
        $html = $this->render(
            self::PROPERTY_FILTER,
            $this->nostoFilterContext(new FilterVisual('color', 'red')),
        );

        self::assertStringContainsString('filter-property-select-preview', $html);
        self::assertStringContainsString('data-preview-hex="red"', $html);
        self::assertStringContainsString('id="facet-Red"', $html);
        self::assertStringContainsString('(3)', $html);
    }

    #[DataProvider('provideUnsafeVisuals')]
    public function testVisualsCannotAddCss(string $type, string $value, string $forbidden): void
    {
        $html = $this->render(self::PROPERTY_FILTER, $this->nostoFilterContext(new FilterVisual($type, $value)));

        self::assertStringNotContainsString($forbidden, html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
        self::assertStringContainsString('id="facet-Red"', $html);
    }

    /**
     * @return iterable<array{0: string, 1: string, 2: string}>
     */
    public static function provideUnsafeVisuals(): iterable
    {
        yield ['color', 'red; position: fixed', 'position: fixed'];
        yield ['color', 'url("https://evil.test")', 'evil.test'];
        yield ['color', 'url(//evil.test/x.png)', 'evil.test'];
        yield ['color', "red\nURL (//evil.test/x.png)", 'evil.test'];
        yield ['image', 'x"><img src=x onerror=alert(1)>', '<img'];
        yield ['image', "x.png'); position: fixed; ('", "x.png')"];
        yield ['image', 'x.png\\', 'x.png\\'];
    }

    #[DataProvider('provideSafeVisuals')]
    public function testVisualsAreShown(string $type, string $value, string $expected): void
    {
        $html = $this->render(self::PROPERTY_FILTER, $this->nostoFilterContext(new FilterVisual($type, $value)));

        self::assertStringContainsString($expected, html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
    }

    /**
     * @return iterable<array{0: string, 1: string, 2: string}>
     */
    public static function provideSafeVisuals(): iterable
    {
        yield ['color', '#ff0000', 'background: #ff0000'];
        yield ['color', 'rgb(1 2 3 / 50%)', 'background: rgb(1 2 3 / 50%)'];
        yield ['color', 'linear-gradient(red, blue)', 'background: linear-gradient(red, blue)'];
        yield ['image', 'https://shop.test/a%20b.png?x=1', "url('https://shop.test/a%20b.png?x=1')"];
    }

    /**
     * Shopware's own filters use the same block, but have no domId. The README recommends this markup to themes.
     */
    public function testThemeCheckboxWorksForNostoAndShopwareFilters(): void
    {
        $theme = [
            self::PROPERTY_FILTER => '{% block component_filter_property_select_checkox_input %}'
                . '<input id="{{ domId ?? id }}" value="{{ id }}">{% endblock %}',
        ];

        $nosto = $this->render(
            self::PROPERTY_FILTER,
            $this->nostoFilterContext(new FilterVisual('color', 'red')),
            $theme,
        );
        $shopware = $this->render(self::PROPERTY_FILTER, $this->shopwareFilterContext('color'), $theme);

        self::assertStringContainsString('<input id="facet-Red" value="Red">', $nosto);
        self::assertStringContainsString('for="facet-Red"', $nosto);
        self::assertStringContainsString('<input id="option-1" value="option-1">', $shopware);
        self::assertStringContainsString('for="option-1"', $shopware);
    }

    public function testThemeLabelWorksForNostoAndShopwareFilters(): void
    {
        $label = '<label class="theme" for="{{ domId ?? id }}"></label>';
        $theme = [
            self::PROPERTY_FILTER => '{% block component_filter_property_select_preview_list_item_label_element %}'
                . $label . '{% endblock %}'
                . '{% block component_filter_multi_select_list_item_label_element %}' . $label . '{% endblock %}',
        ];

        foreach ([null, new FilterVisual('color', 'red')] as $visual) {
            $nosto = $this->render(self::PROPERTY_FILTER, $this->nostoFilterContext($visual), $theme);
            self::assertStringContainsString('<label class="theme" for="facet-Red">', $nosto);
        }

        $shopware = $this->render(self::PROPERTY_FILTER, $this->shopwareFilterContext('color'), $theme);
        self::assertStringContainsString('<label class="theme" for="option-1">', $shopware);
    }

    public function testNostoFilterValuesAreEscaped(): void
    {
        $html = $this->render(self::PROPERTY_FILTER, [
            'elements' => [new FilterValue('"><script>', '"><script>', 3)],
        ] + $this->nostoFilterContext());

        self::assertStringNotContainsString('<script>', $html);
    }

    /**
     * The storefront script reads the value attribute for every property filter.
     */
    #[DataProvider('provideDisplayTypes')]
    public function testShopwarePropertyFilterKeepsShopwareMarkup(string $displayType): void
    {
        $html = $this->render(self::PROPERTY_FILTER, $this->shopwareFilterContext($displayType));

        self::assertStringContainsString('id="option-1"', $html);
        self::assertStringContainsString('value="option-1"', $html);
        self::assertStringNotContainsString('filter-option-count', $html);
        self::assertStringNotContainsString('data-filter-name', $html);
        self::assertSame($displayType === 'color', str_contains($html, 'data-preview-hex'));
        self::assertSame($displayType === 'media', str_contains($html, 'data-preview-image-url'));
    }

    /**
     * @return iterable<array{0: string}>
     */
    public static function provideDisplayTypes(): iterable
    {
        yield ['text'];
        yield ['color'];
        yield ['media'];
    }

    public function testEmptyPropertyFilterRenders(): void
    {
        $html = $this->render(self::PROPERTY_FILTER, [
            'elements' => [],
        ] + $this->nostoFilterContext());

        self::assertStringContainsString('filter-multi-select-list', $html);
    }

    public function testThemeCanOverrideNostoFilterBlocks(): void
    {
        $html = $this->render(self::PROPERTY_FILTER, $this->nostoFilterContext(new FilterVisual('color', 'red')), [
            self::PROPERTY_FILTER => '{% block component_filter_property_select_preview_list_item_label %}'
                . '<b>THEME</b>{{ parent() }}{% endblock %}',
        ]);

        self::assertStringContainsString('<b>THEME</b>', $html);
        self::assertStringContainsString('(3)', $html);
    }

    public function testThemeCanOverrideFilterPanelBlocks(): void
    {
        $filter = new LabelTextFilter('facet', 'Colour', 'colour', [new FilterValue('Red', 'Red', 3)]);
        $context = $this->nostoFilterContext() + [
            'page' => [
                'listing' => [
                    'criteria' => [
                        'extensions' => [
                            'nostoFilters' => [
                                'filters' => [$filter],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $html = $this->render(self::FILTER_PANEL, $context, [
            self::NOSTO_FILTER_ITEMS => '{% block nosto_integration_filter_panel_item_label_text %}'
                . '<b>THEME</b>{{ parent() }}{% endblock %}',
        ]);

        self::assertStringContainsString('<b>THEME</b>', $html);
        self::assertStringContainsString('id="facet-Red"', $html);
    }

    /**
     * A theme that replaces the whole panel block keeps the Nosto filters with one include.
     */
    public function testThemePanelCanIncludeNostoFilters(): void
    {
        $context = $this->panelContext([
            new LabelTextFilter('facet', 'Colour', 'colour', [new FilterValue('Red', 'Red', 3)]),
        ]);
        $panel = '{% block component_filter_panel_items %}<b>THEME</b>INCLUDE{% endblock %}';

        $html = $this->render(self::FILTER_PANEL, $context, [
            self::FILTER_PANEL => str_replace('INCLUDE', '', $panel),
        ]);
        self::assertStringContainsString('<b>THEME</b>', $html);
        self::assertStringNotContainsString('id="facet-Red"', $html);

        $html = $this->render(self::FILTER_PANEL, $context, [
            self::FILTER_PANEL => str_replace(
                'INCLUDE',
                "{% sw_include '@NostoIntegration/" . self::NOSTO_FILTER_ITEMS . "' %}",
                $panel,
            ),
        ]);
        self::assertStringContainsString('<b>THEME</b>', $html);
        self::assertStringContainsString('id="facet-Red"', $html);
    }

    public function testNostoFilterItemsAreEmptyWithoutNostoFilters(): void
    {
        [$twig] = $this->createTwig();

        self::assertSame(
            '',
            trim($twig->render('@NostoIntegration/' . self::NOSTO_FILTER_ITEMS, $this->panelContext([]))),
        );
    }

    public function testPanelRendersRangeAndRatingFilters(): void
    {
        $html = $this->render(self::FILTER_PANEL, $this->panelContext([
            new RangeSliderFilter('price', 'Price', 'price', 1, 99),
            new RatingFilter('rating', 'Rating', 'ratingValue', 5),
        ]));

        self::assertStringContainsString('nosto--range-slider', $html);
        self::assertStringContainsString('name="min-price"', $html);
        self::assertStringContainsString('filter-rating-select', $html);
    }

    public function testPanelKeepsShopwareFiltersWithoutNostoFilters(): void
    {
        $context = $this->panelContext([]);
        $context['listing'] = [
            'aggregations' => new AggregationResultCollection([
                new StatsResult('price', 1, 99, null, null),
            ]),
        ];

        $html = $this->render(self::FILTER_PANEL, $context);

        self::assertStringContainsString('name="min-price"', $html);
    }

    public function testSidebarOfCmsPageRendersTheRealPanel(): void
    {
        $listing = [
            'aggregations' => [
                'elements' => [],
            ],
            'criteria' => [
                'extensions' => [
                    'nostoFilters' => [
                        'filters' => [
                            new LabelTextFilter('facet', 'Colour', 'colour', [new FilterValue('Red', 'Red')]),
                        ],
                    ],
                ],
            ],
        ];
        $cmsPage = new class($listing) {
            /**
             * @param array<string, mixed> $listing
             */
            public function __construct(
                private readonly array $listing,
            ) {
            }

            /**
             * @return array<string, mixed>
             */
            public function getFirstElementOfType(): array
            {
                return [
                    'data' => [
                        'listing' => $this->listing,
                    ],
                ];
            }
        };

        $html = $this->render(self::SIDEBAR_FILTER, $this->baseContext() + [
            'cmsPage' => $cmsPage,
            'block' => [
                'sectionPosition' => 'sidebar',
            ],
        ], [
            self::SIDEBAR_FILTER => '{% block element_sidebar_filter_panel %}<b>THEME</b>{{ parent() }}{% endblock %}',
        ]);

        self::assertStringContainsString('<b>THEME</b>', $html);
        self::assertStringContainsString('is--sidebar', $html);
        self::assertStringContainsString('id="facet-Red"', $html);
    }

    /**
     * The fallback mechanism returns Shopware results while Nosto is enabled.
     */
    public function testSidebarFilterUsesShopwareMarkupWithAggregations(): void
    {
        $html = $this->render(self::SIDEBAR_FILTER, $this->baseContext() + [
            'listing' => [
                'aggregations' => new AggregationResultCollection([
                    new StatsResult('price', 1, 99, null, null),
                ]),
            ],
        ]);

        self::assertSame(1, substr_count($html, 'cms-element-sidebar-filter'));
        self::assertStringContainsString('name="min-price"', $html);
    }

    #[DataProvider('provideHeadlines')]
    public function testSearchHeadline(int $total, int $nostoTotal, string $expected): void
    {
        $html = $this->render('storefront/page/search/index.html.twig', $this->baseContext() + [
            'page' => [
                'searchTerm' => 'shirt',
                'listing' => [
                    'total' => $total,
                    'criteria' => [
                        'extensions' => [
                            'nostoPagination' => new Pagination(24, 0, $nostoTotal),
                        ],
                    ],
                ],
            ],
        ], [], [
            'storefront/page/search/index.html.twig' => '{% block page_search_headline_text %}CORE{% endblock %}',
        ]);

        self::assertSame($expected, trim($html));
    }

    /**
     * @return iterable<string, array{0: int, 1: int, 2: string}>
     */
    public static function provideHeadlines(): iterable
    {
        yield 'Nosto results' => [60, 60, 'search.headlineText 60'];
        yield 'Shopware results after the fallback' => [7, 60, 'search.headlineText 7'];
        // Like Shopware, which counts no products on a page beyond the last one
        yield 'page beyond the last one' => [0, 60, 'CORE'];
        yield 'page beyond a single page' => [0, 5, 'CORE'];
        yield 'no results' => [0, 0, 'CORE'];
    }

    public function testBaseTemplateIncludesTheSearchTaggingAndOneAnalyticsElement(): void
    {
        $html = $this->render('storefront/base.html.twig', $this->baseContext() + [
            'activeRoute' => 'frontend.search.page',
            'page' => [
                'searchTerm' => 'shirt',
                'listing' => [
                    'extensions' => [
                        'nosto_result_id' => 'result-1',
                    ],
                ],
            ],
        ], [], [
            'storefront/base.html.twig' => '{% block base_body_script %}{% endblock %}',
        ]);

        self::assertStringContainsString('"nosto_result_id" style="display:none">result-1<', $html);
        self::assertSame(1, substr_count($html, 'data-nosto-analytics="true"'));
    }

    /**
     * The tracking data of product boxes without the wrapper comes from the listing, which AJAX updates replace.
     * Data on the page would describe the first results only.
     */
    public function testBaseTemplateHasNoListingData(): void
    {
        $context = $this->baseContext() + [
            'activeRoute' => 'frontend.navigation.page',
        ];
        $context['app']['request']->attributes->set('_route', 'frontend.navigation.page');

        $html = $this->render('storefront/base.html.twig', $context, [], [
            'storefront/base.html.twig' => '{% block base_body_script %}{% endblock %}',
        ]);

        self::assertStringContainsString('<div hidden data-nosto-analytics="true"></div>', $html);
        self::assertStringNotContainsString('data-nosto-analytics-options', $html);
    }

    /**
     * @param array<string, string> $themeBlocks
     * @param array<string, string> $themeTemplates
     * @param list<string> $expected
     */
    #[DataProvider('provideThemeOverrides')]
    public function testInspectorFindsLostBlocks(array $themeBlocks, array $themeTemplates, array $expected): void
    {
        [$twig] = $this->createTwig($themeBlocks, [], $themeTemplates);
        $inspector = new ThemeOverrideInspector(
            $twig,
            new NamespaceHierarchyBuilder([]),
            new ArrayAdapter(),
            new NullLogger(),
            $this->viewsOf(NostoIntegration::class),
        );

        $lost = array_map(
            static fn (array $lostBlock): string => $lostBlock['template'] . ' ' . $lostBlock['block'],
            $inspector->findLostBlocks(['TestTheme']),
        );

        self::assertSame($expected, $lost);
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: array<string, string>, 2: list<string>}>
     */
    public static function provideThemeOverrides(): iterable
    {
        $listing = '@TestTheme/' . self::LISTING;

        yield 'block with parent()' => [
            [
                self::LISTING => '{% block element_product_listing_box %}<b>{{ parent() }}</b>{% endblock %}',
            ],
            [],
            [],
        ];
        yield 'block without parent()' => [
            [
                self::LISTING => '{% block element_product_listing_box %}<b></b>{% endblock %}',
            ],
            [],
            [$listing . ' element_product_listing_box'],
        ];
        yield 'outer block without the Nosto block' => [
            [
                self::LISTING => '{% block element_product_listing_col %}<b></b>{% endblock %}',
            ],
            [],
            [$listing . ' element_product_listing_box'],
        ];
        yield 'outer block that keeps the Nosto block' => [
            [
                self::LISTING => '{% block element_product_listing_col %}<b>{% block element_product_listing_box %}'
                                . '{{ parent() }}{% endblock %}</b>{% endblock %}',
            ],
            [],
            [],
        ];
        yield 'outer block with parent()' => [
            [
                self::LISTING => '{% block element_product_listing_row %}<b>{{ parent() }}</b>{% endblock %}',
            ],
            [],
            [],
        ];
        yield 'filter panel without parent()' => [
            [
                self::FILTER_PANEL => '{% block component_filter_panel_items %}<b></b>{% endblock %}',
            ],
            [],
            ['@TestTheme/' . self::FILTER_PANEL . ' component_filter_panel_items'],
        ];
        yield 'filter panel that includes the Nosto filters' => [
            [
                self::FILTER_PANEL => '{% block component_filter_panel_items %}<b>{% sw_include '
                                    . "'@NostoIntegration/" . self::NOSTO_FILTER_ITEMS . "' %}</b>{% endblock %}",
            ],
            [],
            [],
        ];
        yield 'filter panel that includes the Nosto filters with include()' => [
            [
                self::FILTER_PANEL => '{% block component_filter_panel_items %}<b>{{ include('
                                    . "'@NostoIntegration/" . self::NOSTO_FILTER_ITEMS . "') }}</b>{% endblock %}",
            ],
            [],
            [],
        ];
        yield 'filter panel that includes the Nosto filters with sw_include()' => [
            [
                self::FILTER_PANEL => '{% block component_filter_panel_items %}<b>{{ sw_include('
                                    . "'@NostoIntegration/" . self::NOSTO_FILTER_ITEMS . "') }}</b>{% endblock %}",
            ],
            [],
            [],
        ];
        yield 'filter panel that includes the Nosto filters with a name made at runtime' => [
            [
                self::FILTER_PANEL => '{% block component_filter_panel_items %}<b>{{ include('
                                    . "'@NostoIntegration/' ~ name) }}</b>{% endblock %}",
            ],
            [],
            ['@TestTheme/' . self::FILTER_PANEL . ' component_filter_panel_items'],
        ];
        yield 'filter panel that includes a template Nosto only extends' => [
            [
                self::FILTER_PANEL => '{% block component_filter_panel_items %}<b>{% sw_include '
                                    . "'@NostoIntegration/" . self::LISTING . "' %}</b>{% endblock %}",
            ],
            [],
            ['@TestTheme/' . self::FILTER_PANEL . ' component_filter_panel_items'],
        ];
        yield 'filter panel that includes another Nosto template' => [
            [
                self::FILTER_PANEL => '{% block component_filter_panel_items %}<b>{% sw_include '
                                    . "'@NostoIntegration/storefront/component/nosto-integration/search-tagging.html.twig' %}"
                                    . '</b>{% endblock %}',
            ],
            [],
            ['@TestTheme/' . self::FILTER_PANEL . ' component_filter_panel_items'],
        ];
        yield 'outer filter panel block that includes the Nosto filters' => [
            [
                self::FILTER_PANEL => '{% block component_filter_panel %}<b>{% sw_include '
                                    . "'@NostoIntegration/" . self::NOSTO_FILTER_ITEMS . "' %}</b>{% endblock %}",
            ],
            [],
            [],
        ];
        yield 'listing row that includes the Nosto filters' => [
            [
                self::LISTING => '{% block element_product_listing_row %}<b>{% sw_include '
                                . "'@NostoIntegration/" . self::NOSTO_FILTER_ITEMS . "' %}</b>{% endblock %}",
            ],
            [],
            [$listing . ' element_product_listing_row'],
        ];
        yield 'outer block that renders the Nosto block with block()' => [
            [
                self::LISTING => '{% block element_product_listing_col %}'
                                . "<b>{{ block('element_product_listing_box') }}</b>{% endblock %}",
            ],
            [],
            [],
        ];
        yield 'nested Nosto block without parent()' => [
            [
                self::PROPERTY_FILTER => '{% block component_filter_multi_select_list_item %}{{ parent() }}{% endblock %}'
                                        . '{% block component_filter_property_select_preview %}<b></b>{% endblock %}',
            ],
            [],
            ['@TestTheme/' . self::PROPERTY_FILTER . ' component_filter_property_select_preview'],
        ];
        yield 'outer Nosto block without parent() is reported once' => [
            [
                self::PROPERTY_FILTER => '{% block component_filter_multi_select_list_item %}<b></b>{% endblock %}',
            ],
            [],
            ['@TestTheme/' . self::PROPERTY_FILTER . ' component_filter_multi_select_list_item'],
        ];
        yield 'template without sw_extends' => [
            [],
            [
                self::LISTING => '<b></b>',
            ],
            // The listing row encloses the product box, so only the row is reported
            [$listing . ' element_product_listing_row'],
        ];
    }

    public function testInspectorOnlyChecksNamespacesAboveNosto(): void
    {
        $inspector = (new ReflectionClass(ThemeOverrideInspector::class))->newInstanceWithoutConstructor();

        self::assertSame(
            ['TestTheme', 'ParentTheme'],
            $inspector->getNamespacesAboveNosto(
                array_keys($this->buildHierarchy(['@Storefront', '@Plugins', '@ParentTheme', '@TestTheme'])),
            ),
        );
        self::assertSame(
            [],
            $inspector->getNamespacesAboveNosto(
                array_keys($this->buildHierarchy(['@Storefront', '@Plugins', '@TestTheme', '@NostoIntegration'])),
            ),
        );
    }

    public function testInspectorLogsOncePerTemplateOrder(): void
    {
        [$twig] = $this->createTwig([
            self::LISTING => '{% block element_product_listing_box %}<b></b>{% endblock %}',
        ]);
        $hierarchy = $this->createMock(TemplateNamespaceHierarchyBuilderInterface::class);
        $hierarchy->method('buildNamespaceHierarchy')->willReturn($this->buildHierarchy(null));
        // The test environment has no routing or currency extensions, so some core templates cannot be parsed
        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });

        $inspector = new ThemeOverrideInspector(
            $twig,
            new NamespaceHierarchyBuilder([$hierarchy]),
            new ArrayAdapter(),
            $logger,
            $this->viewsOf(NostoIntegration::class),
        );
        $inspector->warnAboutLostBlocks('channel-1_theme-1');
        $inspector->warnAboutLostBlocks('channel-1_theme-1');
        // Another sales channel with the same template order
        $inspector->warnAboutLostBlocks('channel-2_theme-1');

        $lostBlockWarnings = array_filter(
            $warnings,
            static fn (string $message): bool => str_contains($message, 'replaces block'),
        );
        self::assertCount(1, $lostBlockWarnings);
        self::assertStringContainsString('element_product_listing_box', (string) reset($lostBlockWarnings));
    }

    public function testInspectorBuildsTheTemplateOrderOncePerScope(): void
    {
        $hierarchy = $this->createMock(TemplateNamespaceHierarchyBuilderInterface::class);
        $hierarchy->expects(self::exactly(2))
            ->method('buildNamespaceHierarchy')
            ->willReturn($this->buildHierarchy(['@Storefront', '@Plugins', '@TestTheme', '@NostoIntegration']));

        $inspector = new ThemeOverrideInspector(
            $this->createTwig()[0],
            new NamespaceHierarchyBuilder([$hierarchy]),
            new ArrayAdapter(),
            new NullLogger(),
            $this->viewsOf(NostoIntegration::class),
        );
        $inspector->warnAboutLostBlocks('channel-1_theme-1');
        $inspector->warnAboutLostBlocks('channel-1_theme-1');
        $inspector->warnAboutLostBlocks('channel-2_theme-1');
    }

    public function testSidebarFilterIsShownForNostoResultsAndCanBeOverridden(): void
    {
        $context = $this->nostoFilterContext() + [
            'listing' => [
                'aggregations' => [
                    'elements' => [],
                ],
            ],
        ];
        $panel = [
            self::SIDEBAR_FILTER => '{% block element_sidebar_filter_panel %}<b>THEME</b>{% endblock %}',
        ];

        self::assertStringContainsString('<b>THEME</b>', $this->render(self::SIDEBAR_FILTER, $context, $panel));

        $context['context']['context']['extensions']['nostoService']['enabled'] = false;
        self::assertStringNotContainsString('<b>THEME</b>', $this->render(self::SIDEBAR_FILTER, $context, $panel));
    }

    public function testSearchTaggingContainsTheAnalyticsData(): void
    {
        $html = $this->render(self::COMPONENT . 'nosto-integration/search-tagging.html.twig', [
            'page' => [
                'searchTerm' => 'shirt',
                'listing' => [
                    'extensions' => [
                        'nosto_result_id' => 'result-1',
                        'nosto_search_type' => 'keyword',
                        'nosto_search_type_reason' => 'exact',
                    ],
                ],
            ],
        ]);

        self::assertStringContainsString('"nosto_result_id" style="display:none">result-1<', $html);
        self::assertStringContainsString('"nosto_search_type" style="display:none">keyword<', $html);
        self::assertStringContainsString('"nosto_search_type_reason" style="display:none">exact<', $html);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, string> $themeBlocks
     * @param array<string, string> $coreTemplates replace Shopware's own templates
     */
    private function render(
        string $template,
        array $context,
        array $themeBlocks = [],
        array $coreTemplates = [],
    ): string {
        [$twig, $finder] = $this->createTwig($themeBlocks, $coreTemplates);

        return $twig->render($finder->find('@Storefront/' . $template), $context);
    }

    /**
     * @param array<string, string> $themeBlocks blocks of theme templates that extend Shopware's
     * @param array<string, string> $coreTemplates replace Shopware's own templates
     * @param array<string, string> $themeTemplates whole theme templates
     * @return array{0: Environment, 1: TemplateFinder}
     */
    private function createTwig(array $themeBlocks = [], array $coreTemplates = [], array $themeTemplates = []): array
    {
        $theme = [
            '@TestTheme/' . self::COMPONENT . 'product/card/box.html.twig' => 'BOX',
            '@TestTheme/' . self::COMPONENT . 'sorting.html.twig' => '',
            '@TestTheme/storefront/utilities/icon.html.twig' => '',
            '@TestTheme/storefront/utilities/alert.html.twig' => '{{ content }}',
            // Shopware resolves sw_include when it compiles a template, and PHP keeps compiled templates for the
            // whole run. The theme always extends this template, so the compiled panel always includes the theme's.
            '@TestTheme/' . self::NOSTO_FILTER_ITEMS => "{% sw_extends '@NostoIntegration/" . self::NOSTO_FILTER_ITEMS . "' %}",
        ];
        foreach ($themeBlocks as $path => $blocks) {
            $theme['@TestTheme/' . $path] = "{% sw_extends '@Storefront/" . $path . "' %}" . $blocks;
        }

        foreach ($coreTemplates as $path => $source) {
            $theme['@Storefront/' . $path] = $source;
        }

        foreach ($themeTemplates as $path => $source) {
            $theme['@TestTheme/' . $path] = $source;
        }

        $files = new FilesystemLoader();
        $files->addPath($this->viewsOf(Storefront::class), 'Storefront');
        $files->addPath($this->viewsOf(NostoIntegration::class), 'NostoIntegration');
        $loader = new ChainLoader([new ArrayLoader($theme), $files]);

        $hierarchy = $this->createMock(TemplateNamespaceHierarchyBuilderInterface::class);
        $hierarchy->method('buildNamespaceHierarchy')->willReturn($this->buildHierarchy(null));

        $twig = new Environment($loader);
        $scopes = new TemplateScopeDetector(new RequestStack());
        $finder = new TemplateFinder($twig, $loader, '', new NamespaceHierarchyBuilder([$hierarchy]), $scopes);
        $twig->addExtension(new NodeExtension($finder, $scopes));
        $twig->addExtension(new InstanceOfExtension());
        $twig->addExtension(new PhpSyntaxExtension());
        $twig->addExtension(new IconExtension());
        $twig->addFilter(new TwigFilter(
            'trans',
            static fn (string $key, array $values = []): string => $key === 'search.headlineText'
                ? $key . ' ' . $values['%count%']
                : $key,
        ));
        $twig->addFilter(new TwigFilter('sw_sanitize', static fn (string $html): string => $html));
        $twig->addFunction(new TwigFunction('config', static fn (): bool => false));
        $twig->addFunction(new TwigFunction('feature', static fn (): bool => false));

        $twig->addExtension((new ReflectionClass(NostoExtension::class))->newInstanceWithoutConstructor());

        return [$twig, $finder];
    }

    /**
     * @param list<string>|null $views
     * @return array<string, int|string>
     */
    private function buildHierarchy(?array $views, string $appVersion = '9.12.0'): array
    {
        $plugin = (new ReflectionClass(NostoIntegration::class))->newInstanceWithoutConstructor();

        // Shopware passes the version of an app instead of its priority
        $parent = in_array('@ParentTheme', $views ?? [], true) ? [
            'ParentTheme' => 0,
        ] : [];

        return $this->createInheritanceBuilder($views)->build($parent + [
            'TestTheme' => 0,
            'SomeApp' => $appVersion,
            'OtherApp' => '2.0.0',
            'OtherPlugin' => 0,
            'NostoIntegration' => $plugin->getTemplatePriority(),
            'Storefront' => 0,
        ], [
            'TestTheme' => true,
            'Storefront' => true,
        ]);
    }

    /**
     * Newer Shopware versions build the theme inheritance from ThemeRuntimeConfigService,
     * older ones from the storefront plugin registry. Mock whichever the installed version needs.
     *
     * @param list<string>|null $views
     */
    private function createInheritanceBuilder(?array $views): ThemeInheritanceBuilder
    {
        $type = (new ReflectionClass(ThemeInheritanceBuilder::class))
            ->getConstructor()
            ?->getParameters()[0]
            ->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        /** @var class-string $source */
        $source = $type->getName();
        $themeNames = ['TestTheme', 'ParentTheme', 'Storefront'];

        if ($source === ThemeRuntimeConfigService::class) {
            $config = null;
            if ($views !== null) {
                $reflection = new ReflectionClass(ThemeRuntimeConfig::class);
                $config = $reflection->newInstanceWithoutConstructor();
                $reflection->getProperty('viewInheritance')->setValue($config, $views);
            }

            $themes = $this->createMock(ThemeRuntimeConfigService::class);
            $themes->method('getRuntimeConfigByName')->willReturn($config);
            $themes->method('getActiveThemeNames')->willReturn($themeNames);

            return new ThemeInheritanceBuilder($themes);
        }

        $configurations = new StorefrontPluginConfigurationCollection();
        foreach ($themeNames as $name) {
            $configuration = new StorefrontPluginConfiguration($name);
            $configuration->setIsTheme(true);
            if ($name === 'TestTheme' && $views !== null) {
                $configuration->setViewInheritance($views);
            }
            $configurations->add($configuration);
        }

        $registry = $this->createMock($source);
        $registry->method('getConfigurations')->willReturn($configurations);
        if (method_exists($source, 'getByTechnicalName')) {
            $registry->method('getByTechnicalName')->willReturnCallback($configurations->getByTechnicalName(...));
        }

        return new ThemeInheritanceBuilder($registry);
    }

    /**
     * @param class-string $bundle
     */
    private function viewsOf(string $bundle): string
    {
        return dirname((string) (new ReflectionClass($bundle))->getFileName()) . '/Resources/views';
    }

    /**
     * @return array<string, mixed>
     */
    private function baseContext(bool $nostoEnabled = true): array
    {
        $request = Request::create('https://shop.test/search?search=shirt');
        $request->attributes->set('_route', 'frontend.search.page');
        $request->attributes->set('navigationId', 'category-1');

        return [
            'app' => [
                'request' => $request,
            ],
            'context' => [
                'context' => [
                    'extensions' => [
                        'nostoService' => [
                            'enabled' => $nostoEnabled,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listingContext(bool $nostoEnabled = true): array
    {
        $products = [
            [
                'id' => 'product-1',
                'productNumber' => 'SW1',
            ],
            [
                'id' => 'product-2',
                'productNumber' => 'SW2',
            ],
        ];
        $searchResult = new class($products) implements \IteratorAggregate {
            public int $total = 2;

            public int $limit = 24;

            public int $page = 1;

            /**
             * @var array<string, mixed>
             */
            public array $criteria = [];

            /**
             * @param list<array<string, string>> $elements
             */
            public function __construct(
                public array $elements,
            ) {
            }

            public function getIterator(): \ArrayIterator
            {
                return new \ArrayIterator($this->elements);
            }
        };

        return $this->baseContext($nostoEnabled) + [
            'searchResult' => $searchResult,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nostoFilterContext(?FilterVisual $visual = null): array
    {
        return $this->baseContext() + [
            'elements' => [new FilterValue('Red', 'Red', 3, false, $visual)],
            'name' => 'facet',
            'displayName' => 'Colour',
            'displayType' => 'text',
            'propertyName' => 'Colour',
            'pluginSelector' => 'filter-property-select',
        ];
    }

    /**
     * @param Filter[] $filters
     * @return array<string, mixed>
     */
    private function panelContext(array $filters): array
    {
        return $this->baseContext() + [
            'page' => [
                'listing' => [
                    'criteria' => [
                        'extensions' => [
                            'nostoFilters' => [
                                'filters' => $filters,
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Runs the plugin's own code that puts Nosto's total on the database result.
     *
     * @param list<ProductEntity> $products
     */
    private function fetchProducts(array $products, Criteria $criteria): EntitySearchResult
    {
        $repository = new class($products) {
            /**
             * @param list<ProductEntity> $products
             */
            public function __construct(
                private readonly array $products,
            ) {
            }

            public function search(Criteria $criteria): EntitySearchResult
            {
                return new EntitySearchResult(
                    'product',
                    count($this->products),
                    new ProductCollection($this->products),
                    null,
                    $criteria,
                    Context::createDefaultContext(),
                );
            }
        };
        $helper = new class($repository) {
            use SearchResultHelper;

            public function __construct(
                private readonly object $salesChannelProductRepository,
            ) {
            }

            public function fetch(Criteria $criteria, SalesChannelContext $context): EntitySearchResult
            {
                return $this->fetchProducts($criteria, $context);
            }
        };

        return $helper->fetch($criteria, $this->createMock(SalesChannelContext::class));
    }

    /**
     * @return array<string, mixed>
     */
    private function shopwareFilterContext(string $displayType): array
    {
        return [
            'elements' => [[
                'id' => 'option-1',
                'colorHexCode' => '#ff0000',
                'media' => [
                    'url' => 'https://shop.test/red.png',
                ],
                'translated' => [
                    'name' => 'Red',
                ],
            ]],
            'name' => 'properties',
            'displayName' => 'Colour',
            'displayType' => $displayType,
            'propertyName' => 'Colour',
            'pluginSelector' => 'filter-property-select',
        ] + $this->baseContext();
    }
}
