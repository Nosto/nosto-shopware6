<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Decorator\Core;

use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Search\Request\Handler\SortHandlers\RecommendationSortingHandler;
use Nosto\NostoIntegration\Struct\NostoService;
use Nosto\NostoIntegration\Struct\Pagination;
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
use Shopware\Core\Content\Product\SalesChannel\Listing\AbstractProductListingRoute;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\CompositeListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Listing\ResolveCriteriaProductListingRoute;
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
     * @return iterable<string, array{nostoHandles: bool, nostoProductIds: list<string>, repositoryFails: bool, expectCoreRouteCall: bool, merchandisingOffered: ?bool, order?: string, expectedSorting?: string}>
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
    ): void {
        $processor = new CountingListingProcessor(
            $nostoProductIds,
            ['name-asc', 'score', self::MERCHANDISING],
            // Page 2 of 24 products, as Nosto requested it
            $nostoProductIds !== [] ? new Pagination(24, 24, 100) : null,
        );

        $coreRoute = $this->createMock(AbstractProductListingRoute::class);
        $coreRoute->expects($expectCoreRouteCall ? self::once() : self::never())
            ->method('load')
            ->willReturnCallback(
                static fn (string $categoryId, Request $request, SalesChannelContext $context, Criteria $criteria) => new ProductListingRouteResponse(
                    ProductListingResult::createFrom(new EntitySearchResult(
                        'product',
                        0,
                        new ProductCollection(),
                        null,
                        $criteria,
                        $context->getContext(),
                    )),
                ),
            );

        $logger = $this->createErrorCollectingLogger();
        $nostoRoute = $this->createNostoRoute($coreRoute, $logger, $repositoryFails);

        $dispatcher = new EventDispatcher();
        $resultEvents = 0;
        $dispatcher->addListener(ProductListingResultEvent::class, static function () use (&$resultEvents): void {
            ++$resultEvents;
        });
        $subscriber = $this->getMockBuilder(ProductListingResultSubscriber::class)
            ->setConstructorArgs([$this->createMock(ConfigProvider::class)])
            ->onlyMethods(['onProductListingResult'])
            ->getMock();
        $subscriber->expects(self::once())->method('onProductListingResult');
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
        $response = $route->load(self::CATEGORY_ID, $request, $this->createContext($nostoHandles), new Criteria());

        self::assertSame(1, $processor->prepareCalls, 'prepare() must run once');
        self::assertSame(1, $processor->processCalls, 'process() must run once');
        self::assertSame(1, $resultEvents, 'ProductListingResultEvent must be dispatched once');
        $expectedErrors = $repositoryFails ? ['An unexpected error occurred: Product repository failed'] : [];
        self::assertSame($expectedErrors, $logger->errors);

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
            self::assertSame(['p1', 'p2'], array_values($result->getEntities()->getIds()));
            // The paging processor only runs after the Nosto route has returned, so the impression
            // must get the page from Nosto's pagination.
            self::assertSame([2], $nostoRoute->impressionPages);
        } else {
            self::assertSame([], $nostoRoute->impressionPages);
        }
    }

    private function createNostoRoute(
        AbstractProductListingRoute $coreRoute,
        AbstractLogger $logger,
        bool $repositoryFails,
    ): ImpressionSpyProductListingRoute {
        $category = new CategoryEntity();
        $category->setId(self::CATEGORY_ID);
        $category->setProductAssignmentType(CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT);
        $category->setSeoUrls(new SeoUrlCollection());

        $categoryRepository = $this->createMock(EntityRepository::class);
        $categoryRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context) => new EntitySearchResult(
                'category',
                1,
                new CategoryCollection([$category]),
                null,
                $criteria,
                $context,
            ),
        );

        $productRepository = $this->createMock(SalesChannelRepository::class);
        $productRepository->method('search')->willReturnCallback(
            function (Criteria $criteria, SalesChannelContext $context) use ($repositoryFails) {
                if ($repositoryFails) {
                    throw new RuntimeException('Product repository failed');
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
        // No app token: the category impression is skipped, so no Nosto API call is made.
        $configProvider->method('getAppToken')->willReturn('');

        return new ImpressionSpyProductListingRoute(
            $coreRoute,
            $productRepository,
            $categoryRepository,
            $this->createMock(ProductStreamBuilderInterface::class),
            $configProvider,
            $logger,
            $this->createMock(Account\Provider::class),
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
                $message = (string) $message;
                // The skipped impression (no app token) is expected and logged on purpose.
                if (!str_contains($message, 'No app token found')) {
                    $this->errors[] = $message;
                }
            }
        };
    }
}
