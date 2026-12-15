<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Decorator\Core;

use Nosto\NostoIntegration\Decorator\Core\Content\Product\SalesChannel\Listing\ProductListingRoute;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Search\Analytics\CategoryImpressionSender;
use Nosto\NostoIntegration\Search\Request\Handler\SortHandlers\RecommendationSortingHandler;
use Nosto\NostoIntegration\Struct\NostoService;
use Nosto\NostoIntegration\Struct\Pagination;
use Nosto\NostoIntegration\Subscriber\CategoryImpressionSubscriber;
use Nosto\NostoIntegration\Subscriber\ProductListingResultSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\Events\ProductListingResultEvent;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\ProductException;
use Shopware\Core\Content\Product\SalesChannel\Listing\AbstractProductListingRoute;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\CompositeListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Listing\ResolveCriteriaProductListingRoute;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilderInterface;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * Runs the Nosto listing decorator inside Shopware's ResolveCriteriaProductListingRoute, as the service
 * decoration priorities wire it (core -2000 outside, Nosto -1000 inside), and checks that the listing
 * processors and ProductListingResultEvent run only once per category request.
 */
final class ProductListingRouteSingleProcessingTest extends TestCase
{
    private const CATEGORY_ID = 'category-id';

    private const MERCHANDISING = RecommendationSortingHandler::MERCHANDISING_SORTING_KEY;

    /**
     * merchandisingOffered: null when not checked. With Nosto disabled, ProductListingResultSubscriber
     * removes the merchandising sorting, but it is mocked here. The Shopware fallback leaves the sortings alone.
     *
     * @return iterable<string, array{nostoHandles: bool, nostoProductIds: list<string>, repositoryFails: bool, expectCoreRouteCall: bool, merchandisingOffered: ?bool, order?: string, expectedSorting?: string, phpError?: bool, categoryExists?: bool}>
     */
    public static function scenarios(): iterable
    {
        yield 'Nosto handles the listing' => [
            'nostoHandles' => true,
            'nostoProductIds' => ['p1', 'p2'],
            'repositoryFails' => false,
            'expectCoreRouteCall' => false,
            'merchandisingOffered' => true,
        ];
        yield 'Nosto has no results, fallback to Shopware listing' => [
            'nostoHandles' => true,
            'nostoProductIds' => [],
            'repositoryFails' => false,
            'expectCoreRouteCall' => true,
            'merchandisingOffered' => true,
            'expectedSorting' => 'name-asc',
        ];
        yield 'Error in the Nosto route, fallback to Shopware listing' => [
            'nostoHandles' => true,
            'nostoProductIds' => ['p1', 'p2'],
            'repositoryFails' => true,
            'expectCoreRouteCall' => true,
            'merchandisingOffered' => true,
            'expectedSorting' => 'name-asc',
        ];
        yield 'PHP error in the Nosto route, fallback to Shopware listing' => [
            'nostoHandles' => true,
            'nostoProductIds' => ['p1', 'p2'],
            'repositoryFails' => true,
            'expectCoreRouteCall' => true,
            'merchandisingOffered' => true,
            'phpError' => true,
        ];
        yield 'Unknown category, Shopware listing handles it' => [
            'nostoHandles' => true,
            'nostoProductIds' => ['p1', 'p2'],
            'repositoryFails' => false,
            'expectCoreRouteCall' => true,
            'merchandisingOffered' => true,
            'categoryExists' => false,
        ];
        yield 'Nosto disabled, Shopware listing' => [
            'nostoHandles' => false,
            'nostoProductIds' => [],
            'repositoryFails' => false,
            'expectCoreRouteCall' => true,
            'merchandisingOffered' => null,
        ];
        yield 'Nosto has no results, fallback to Shopware listing, sorted by merchandising' => [
            'nostoHandles' => true,
            'nostoProductIds' => [],
            'repositoryFails' => false,
            'expectCoreRouteCall' => true,
            'merchandisingOffered' => true,
            'order' => self::MERCHANDISING,
            'expectedSorting' => self::MERCHANDISING,
        ];
    }

    /**
     * @param list<string> $nostoProductIds
     */
    #[DataProvider('scenarios')]
    public function testProcessorsAndResultEventRunOncePerRequest(
        bool $nostoHandles,
        array $nostoProductIds,
        bool $repositoryFails,
        bool $expectCoreRouteCall,
        ?bool $merchandisingOffered,
        ?string $order = null,
        ?string $expectedSorting = null,
        bool $phpError = false,
        bool $categoryExists = true,
    ): void {
        $processor = new CountingListingProcessor(
            $nostoProductIds,
            ['name-asc', 'score', self::MERCHANDISING],
            // Page 2 of 24 products, as Nosto requested it
            $nostoProductIds !== [] ? new Pagination(24, 24, 100) : null,
        );

        // The request and criteria Shopware's listing is loaded with.
        $coreCalls = [];
        $coreRoute = $this->createMock(AbstractProductListingRoute::class);
        $coreRoute->expects($expectCoreRouteCall ? self::once() : self::never())
            ->method('load')
            ->willReturnCallback(
                static function (
                    string $categoryId,
                    Request $request,
                    SalesChannelContext $context,
                    Criteria $criteria,
                ) use (
                    $categoryExists,
                    &$coreCalls
                ): ProductListingRouteResponse {
                    $coreCalls[] = [
                        'request' => $request,
                        'criteria' => $criteria,
                    ];
                    if (!$categoryExists) {
                        // As Shopware's listing route does
                        throw ProductException::categoryNotFound($categoryId);
                    }

                    return new ProductListingRouteResponse(
                        ProductListingResult::createFrom(new EntitySearchResult(
                            'product',
                            0,
                            new ProductCollection(),
                            null,
                            $criteria,
                            $context->getContext(),
                        )),
                    );
                },
            );

        // Records each impression with the product ids and page it is sent with.
        $impressions = [];
        $impressionSender = $this->createMock(CategoryImpressionSender::class);
        $impressionSender->method('send')->willReturnCallback(
            static function (
                SalesChannelContext $context,
                array $products,
                CategoryEntity $category,
                int $page,
            ) use (&$impressions): void {
                $impressions[] = [
                    'category' => $category->getId(),
                    'productIds' => array_map(
                        static fn (ProductEntity $product): string => $product->getId(),
                        $products,
                    ),
                    'page' => $page,
                ];
            },
        );
        $impressionSubscriber = new CategoryImpressionSubscriber($impressionSender);

        $logger = $this->createErrorCollectingLogger();
        $nostoRoute = $this->createNostoRoute(
            $coreRoute,
            $logger,
            $repositoryFails,
            $impressionSubscriber,
            $phpError,
            $categoryExists,
        );

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($impressionSubscriber);
        // A subscriber that hides a product. The impression must not include it.
        $dispatcher->addListener(
            ProductListingResultEvent::class,
            static function (ProductListingResultEvent $event): void {
                $event->getResult()->remove('p2');
            },
        );
        $resultEvents = 0;
        $dispatcher->addListener(ProductListingResultEvent::class, static function () use (&$resultEvents): void {
            ++$resultEvents;
        });
        $subscriber = $this->getMockBuilder(ProductListingResultSubscriber::class)
            ->setConstructorArgs([$this->createMock(ConfigProvider::class)])
            ->onlyMethods(['onProductListingResult'])
            ->getMock();
        // Not dispatched when Shopware's listing throws.
        $subscriber->expects($categoryExists ? self::once() : self::never())->method('onProductListingResult');
        $dispatcher->addSubscriber($subscriber);

        $route = new ResolveCriteriaProductListingRoute(
            $nostoRoute,
            $dispatcher,
            new CompositeListingProcessor([$processor]),
        );

        $request = Request::create('/navigation/' . self::CATEGORY_ID, 'GET', array_filter([
            'p' => 2,
            'order' => $order,
        ], static fn (mixed $value): bool => $value !== null));
        if (!$categoryExists) {
            try {
                $route->load(self::CATEGORY_ID, $request, $this->createContext($nostoHandles), new Criteria());
                self::fail('Shopware\'s category not found error must reach the caller');
            } catch (ProductException $e) {
                self::assertSame(ProductException::CATEGORY_NOT_FOUND, $e->getErrorCode());
            }
            self::assertSame([], $logger->errors, 'Shopware\'s error must not be logged as a Nosto error');
            self::assertSame([], $impressions);
            $this->assertShopwareListingGetsTheOriginalInput($coreCalls, $request, $nostoHandles);

            return;
        }

        $response = $route->load(self::CATEGORY_ID, $request, $this->createContext($nostoHandles), new Criteria());

        self::assertSame(1, $processor->prepareCalls, 'prepare() must run once');
        self::assertSame(1, $processor->processCalls, 'process() must run once');
        self::assertSame(1, $resultEvents, 'ProductListingResultEvent must be dispatched once');
        $expectedErrors = $repositoryFails ? ['An unexpected error occurred: Product repository failed'] : [];
        self::assertSame($expectedErrors, $logger->errors);

        $this->assertShopwareListingGetsTheOriginalInput($coreCalls, $request, $nostoHandles);

        $result = $response->getResult();
        self::assertSame(self::CATEGORY_ID, $result->getCurrentFilter('navigationId'));
        self::assertNull($result->getAvailableSortings()->getByKey('score'));
        self::assertNotNull($result->getAvailableSortings()->getByKey('name-asc'));
        if ($merchandisingOffered !== null) {
            self::assertSame(
                $merchandisingOffered,
                $result->getAvailableSortings()->getByKey(self::MERCHANDISING) !== null,
                'merchandising sorting offered',
            );
        }
        if ($expectedSorting !== null) {
            self::assertSame($expectedSorting, $result->getSorting());
        }
        self::assertSame(2, $result->getPage());
        if (!$expectCoreRouteCall) {
            self::assertSame(['p1'], array_keys($result->getElements()));
            // The paging processor only runs after the Nosto route has returned, so the impression
            // gets the page from Nosto's pagination.
            self::assertSame(
                [[
                    'category' => self::CATEGORY_ID,
                    'productIds' => ['p1'],
                    'page' => 2,
                ]],
                $impressions,
            );
        } else {
            self::assertSame([], $impressions);
        }
    }

    public function testDecoratorReplacingTheNostoResultSendsOnlyNostoProducts(): void
    {
        [$impressionSubscriber, $impressions] = $this->createRecordingImpressionSubscriber();
        $nostoRoute = $this->createNostoRoute(
            $this->createMock(AbstractProductListingRoute::class),
            $this->createErrorCollectingLogger(),
            false,
            $impressionSubscriber,
            false,
            true,
        );

        // Another plugin's decorator between Nosto and Shopware's outer route: returns a new result with its own
        // product x1 first.
        $replacingRoute = new class($nostoRoute) extends AbstractProductListingRoute {
            public function __construct(
                private readonly AbstractProductListingRoute $decorated,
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
                $nostoResult = $this->decorated->load($categoryId, $request, $context, $criteria)->getResult();
                $x1 = new ProductEntity();
                $x1->setId('x1');
                $products = new ProductCollection([$x1, ...array_values($nostoResult->getElements())]);

                return new ProductListingRouteResponse(ProductListingResult::createFrom(new EntitySearchResult(
                    'product',
                    $products->count(),
                    $products,
                    null,
                    $criteria,
                    $context->getContext(),
                )));
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($impressionSubscriber);
        $route = new ResolveCriteriaProductListingRoute(
            $replacingRoute,
            $dispatcher,
            new CompositeListingProcessor([
                new CountingListingProcessor(['p1', 'p2'], ['name-asc'], new Pagination(24, 24, 100)),
            ]),
        );

        $request = Request::create('/navigation/' . self::CATEGORY_ID, 'GET', [
            'p' => 2,
        ]);
        $result = $route->load(self::CATEGORY_ID, $request, $this->createContext(true), new Criteria())->getResult();

        self::assertSame(['x1', 'p1', 'p2'], array_keys($result->getElements()));
        self::assertSame(
            [[
                'category' => self::CATEGORY_ID,
                'productIds' => ['p1', 'p2'],
                'page' => 2,
            ]],
            $impressions->getArrayCopy(),
        );
    }

    public function testStaleImpressionIsNotSentForALaterShopwareListing(): void
    {
        [$impressionSubscriber, $impressions] = $this->createRecordingImpressionSubscriber();
        $request = Request::create('/navigation/' . self::CATEGORY_ID);
        $category = new CategoryEntity();
        $category->setId(self::CATEGORY_ID);

        // An earlier Nosto load of the category on this request, whose result event was never dispatched.
        $product = new ProductEntity();
        $product->setId('p1');
        $staleListing = ProductListingResult::createFrom(new EntitySearchResult(
            'product',
            1,
            new ProductCollection([$product]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));
        $impressionSubscriber->deferImpression($request, $staleListing, $category, 1);

        // Loaded again, now by Shopware, with the same product.
        $coreRoute = $this->createMock(AbstractProductListingRoute::class);
        $coreRoute->method('load')->willReturnCallback(
            static fn (string $categoryId, Request $request, SalesChannelContext $context, Criteria $criteria) => new ProductListingRouteResponse(
                ProductListingResult::createFrom(new EntitySearchResult(
                    'product',
                    1,
                    new ProductCollection([$product]),
                    null,
                    $criteria,
                    $context->getContext(),
                )),
            ),
        );
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($impressionSubscriber);
        $route = new ResolveCriteriaProductListingRoute(
            $this->createNostoRoute(
                $coreRoute,
                $this->createErrorCollectingLogger(),
                false,
                $impressionSubscriber,
                false,
                true,
            ),
            $dispatcher,
            new CompositeListingProcessor([new CountingListingProcessor()]),
        );

        $route->load(self::CATEGORY_ID, $request, $this->createContext(false), new Criteria());

        self::assertSame([], $impressions->getArrayCopy());
    }

    /**
     * @return array{0: CategoryImpressionSubscriber, 1: \ArrayObject<int, array{category: ?string, productIds: list<string>, page: int}>}
     */
    private function createRecordingImpressionSubscriber(): array
    {
        $impressions = new \ArrayObject();
        $sender = $this->createMock(CategoryImpressionSender::class);
        $sender->method('send')->willReturnCallback(
            static function (
                SalesChannelContext $context,
                array $products,
                CategoryEntity $category,
                int $page,
            ) use ($impressions): void {
                $impressions->append([
                    'category' => $category->getId(),
                    'productIds' => array_map(
                        static fn (ProductEntity $product): string => $product->getId(),
                        $products,
                    ),
                    'page' => $page,
                ]);
            },
        );

        return [new CategoryImpressionSubscriber($sender), $impressions];
    }

    /**
     * Shopware's listing gets the request and criteria without what the Nosto route changed.
     *
     * @param list<array{request: Request, criteria: Criteria}> $coreCalls
     */
    private function assertShopwareListingGetsTheOriginalInput(
        array $coreCalls,
        Request $request,
        bool $nostoHandles,
    ): void {
        foreach ($coreCalls as $call) {
            // Not handled by Nosto: the request itself. Otherwise a copy, as Nosto may have changed the request.
            self::assertSame(!$nostoHandles, $call['request'] === $request);
            self::assertSame('/navigation/' . self::CATEGORY_ID, $call['request']->getPathInfo());

            foreach ($call['criteria']->getFilters() as $filter) {
                self::assertNotInstanceOf(ProductAvailableFilter::class, $filter);
                self::assertNotContains('product.categoriesRo.id', $filter->getFields());
            }
            self::assertFalse($call['criteria']->hasAssociation('options'));
        }
    }

    private function createNostoRoute(
        AbstractProductListingRoute $coreRoute,
        AbstractLogger $logger,
        bool $repositoryFails,
        CategoryImpressionSubscriber $impressionSubscriber,
        bool $phpError,
        bool $categoryExists,
    ): ProductListingRoute {
        $category = new CategoryEntity();
        $category->setId(self::CATEGORY_ID);
        $category->setProductAssignmentType(CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT);
        $category->setSeoUrls(new SeoUrlCollection());

        $categoryRepository = $this->createMock(EntityRepository::class);
        $categoryRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context) => new EntitySearchResult(
                'category',
                $categoryExists ? 1 : 0,
                new CategoryCollection($categoryExists ? [$category] : []),
                null,
                $criteria,
                $context,
            ),
        );

        $productRepository = $this->createMock(SalesChannelRepository::class);
        $productRepository->method('search')->willReturnCallback(
            function (Criteria $criteria, SalesChannelContext $context) use ($repositoryFails, $phpError) {
                if ($repositoryFails) {
                    throw $phpError
                        ? new \TypeError('Product repository failed')
                        : new RuntimeException('Product repository failed');
                }

                $products = new ProductCollection();
                foreach ($criteria->getIds() as $id) {
                    $products->add($this->createProduct((string) $id));
                }

                return new EntitySearchResult(
                    'product',
                    $products->count(),
                    $products,
                    null,
                    $criteria,
                    $context->getContext(),
                );
            },
        );

        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isEnabledFallbackMechanism')->willReturn(true);

        return new ProductListingRoute(
            $coreRoute,
            $productRepository,
            $categoryRepository,
            $this->createMock(ProductStreamBuilderInterface::class),
            $configProvider,
            $logger,
            $impressionSubscriber,
        );
    }

    private function createContext(bool $nostoHandles): SalesChannelContext
    {
        $shopwareContext = Context::createDefaultContext();
        if ($nostoHandles) {
            $nostoService = new NostoService();
            $nostoService->enable();
            $shopwareContext->addExtension('nostoService', $nostoService);
        }

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-id');
        $salesChannel->setNavigationCategoryId('root-category-id');

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getContext')->willReturn($shopwareContext);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getSalesChannelId')->willReturn('sales-channel-id');
        $context->method('getLanguageId')->willReturn('language-id');

        return $context;
    }

    private function createProduct(string $id): ProductEntity
    {
        $product = new ProductEntity();
        $product->setId($id);
        $product->setProductNumber('SW-' . $id);

        return $product;
    }

    private function createErrorCollectingLogger(): AbstractLogger
    {
        return new class() extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $errors = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->errors[] = (string) $message;
            }
        };
    }
}
