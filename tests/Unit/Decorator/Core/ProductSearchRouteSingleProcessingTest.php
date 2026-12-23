<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Decorator\Core;

use Nosto\NostoIntegration\Decorator\Core\Content\Product\SalesChannel\Search\ProductSearchRoute;
use Nosto\NostoIntegration\Enums\CustomerDataMode;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Search\Analytics\DeferredAnalyticsDispatcher;
use Nosto\NostoIntegration\Search\ProductIdentifierResolver;
use Nosto\NostoIntegration\Search\Request\Handler\SortHandlers\RecommendationSortingHandler;
use Nosto\NostoIntegration\Search\Request\Handler\SortingHandlerService;
use Nosto\NostoIntegration\Struct\NostoService;
use Nosto\NostoIntegration\Struct\Pagination;
use Nosto\NostoIntegration\Subscriber\ProductListingResultSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Shopware\Core\Content\Product\Events\ProductSearchResultEvent;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\Processor\CompositeListingProcessor;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\Search\AbstractProductSearchRoute;
use Shopware\Core\Content\Product\SalesChannel\Search\ProductSearchRouteResponse;
use Shopware\Core\Content\Product\SalesChannel\Search\ResolvedCriteriaProductSearchRoute;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchBuilderInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\RequestCriteriaBuilder;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * Runs the Nosto search decorator inside Shopware's ResolvedCriteriaProductSearchRoute, as the service
 * decoration priorities wire it (core -2000 outside, Nosto -1000 inside), and checks that the listing
 * processors and ProductSearchResultEvent run only once per search request.
 */
final class ProductSearchRouteSingleProcessingTest extends TestCase
{
    private const MERCHANDISING = RecommendationSortingHandler::MERCHANDISING_SORTING_KEY;

    private const SCORE = ResolvedCriteriaProductSearchRoute::DEFAULT_SEARCH_SORT;

    private const ALL_SORTINGS = ['name-asc', self::SCORE, self::MERCHANDISING];

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function nostoHandledScenarios(): iterable
    {
        yield 'merchandising default sorting' => [
            'defaultSorting' => self::MERCHANDISING,
            'nostoSortingPriority' => null,
            'removedSorting' => self::SCORE,
        ];
        yield 'score default sorting' => [
            'defaultSorting' => self::SCORE,
            'nostoSortingPriority' => null,
            'removedSorting' => self::MERCHANDISING,
        ];
        yield 'other default sorting, Nosto sorting has a priority' => [
            'defaultSorting' => 'name-asc',
            'nostoSortingPriority' => 0,
            'removedSorting' => self::SCORE,
        ];
        yield 'other default sorting, Nosto sorting has no priority' => [
            'defaultSorting' => 'name-asc',
            'nostoSortingPriority' => null,
            'removedSorting' => self::MERCHANDISING,
        ];
        yield 'other default sorting, Nosto sorting has a negative priority' => [
            'defaultSorting' => 'name-asc',
            'nostoSortingPriority' => -1,
            'removedSorting' => self::MERCHANDISING,
        ];
        // The sorting is removed even when the request is sorted by it (e.g. an old link; older Shopware versions set
        // order=score on every search without an order). Both return Nosto's relevance order, so the kept one is
        // selected. The listing default differs, so these fail if Shopware falls back to it.
        yield 'merchandising default sorting, sorted by score' => [
            'defaultSorting' => self::MERCHANDISING,
            'nostoSortingPriority' => null,
            'removedSorting' => self::SCORE,
            'order' => self::SCORE,
            'listingDefaultSorting' => 'name-asc',
            'expectedSorting' => self::MERCHANDISING,
        ];
        yield 'score default sorting, sorted by merchandising' => [
            'defaultSorting' => self::SCORE,
            'nostoSortingPriority' => null,
            'removedSorting' => self::MERCHANDISING,
            'order' => self::MERCHANDISING,
            'listingDefaultSorting' => 'name-asc',
            'expectedSorting' => self::SCORE,
        ];
        yield 'Nosto sorting has no priority, sorted by merchandising' => [
            'defaultSorting' => 'name-asc',
            'nostoSortingPriority' => null,
            'removedSorting' => self::MERCHANDISING,
            'order' => self::MERCHANDISING,
            'expectedSorting' => self::SCORE,
        ];
        yield 'Nosto sorting has a priority, sorted by score' => [
            'defaultSorting' => 'name-asc',
            'nostoSortingPriority' => 0,
            'removedSorting' => self::SCORE,
            'order' => self::SCORE,
            'expectedSorting' => self::MERCHANDISING,
        ];
        yield 'sorted by another sorting' => [
            'defaultSorting' => self::MERCHANDISING,
            'nostoSortingPriority' => null,
            'removedSorting' => self::SCORE,
            'order' => 'name-asc',
            'expectedSorting' => 'name-asc',
        ];
        // Without a search default the route uses the listing default
        yield 'no search default, merchandising listing default' => [
            'defaultSorting' => '',
            'nostoSortingPriority' => null,
            'removedSorting' => self::SCORE,
            'listingDefaultSorting' => self::MERCHANDISING,
        ];
    }

    #[DataProvider('nostoHandledScenarios')]
    public function testNostoSearchIsProcessedOnce(
        string $defaultSorting,
        ?int $nostoSortingPriority,
        string $removedSorting,
        ?string $order = null,
        ?string $listingDefaultSorting = null,
        ?string $expectedSorting = null,
    ): void {
        $run = $this->runSearch(
            nostoHandles: true,
            nostoProductIds: ['p1', 'p2'],
            repositoryFails: false,
            expectCoreRouteCall: false,
            defaultSorting: $defaultSorting,
            nostoSortingPriority: $nostoSortingPriority,
            order: $order,
            listingDefaultSorting: $listingDefaultSorting,
        );

        $result = $run['response']->getListingResult();
        self::assertSame(['p1', 'p2'], array_values($result->getEntities()->getIds()));
        foreach (self::ALL_SORTINGS as $key) {
            if ($key === $removedSorting) {
                self::assertNull($result->getAvailableSortings()->getByKey($key), $key . ' must be removed');
            } else {
                self::assertNotNull($result->getAvailableSortings()->getByKey($key), $key . ' must be kept');
            }
        }
        self::assertSame([], $run['errors']);
        self::assertSame(1, $run['impressions'], 'the search impression must be sent once');
        self::assertSame(2, $result->getPage());
        if ($expectedSorting !== null) {
            self::assertSame($expectedSorting, $result->getSorting());
        }
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function shopwareSearchScenarios(): iterable
    {
        // The Shopware fallback leaves the sortings alone. The current sorting is not checked here: Shopware
        // before 6.6.x sets order=score on every search without an order.
        yield 'Nosto has no results, fallback to Shopware search' => [
            'nostoHandles' => true,
            'repositoryFails' => false,
            'expectedErrors' => [],
            // The impression is sent before the fallback check, so zero-result searches are tracked
            'expectedImpressions' => 1,
            'merchandisingOffered' => true,
        ];
        yield 'Error in the Nosto route, fallback to Shopware search' => [
            'nostoHandles' => true,
            'repositoryFails' => true,
            'expectedErrors' => ['An unexpected error occurred: Product repository failed'],
            'expectedImpressions' => 0,
            'merchandisingOffered' => true,
        ];
        yield 'Nosto disabled, Shopware search' => [
            'nostoHandles' => false,
            'repositoryFails' => false,
            'expectedErrors' => [],
            'expectedImpressions' => 0,
            // ProductListingResultSubscriber removes it here, but it is mocked in this test
            'merchandisingOffered' => null,
        ];
        yield 'Nosto has no results, fallback to Shopware search, sorted by merchandising' => [
            'nostoHandles' => true,
            'repositoryFails' => false,
            'expectedErrors' => [],
            'expectedImpressions' => 1,
            'merchandisingOffered' => true,
            'order' => self::MERCHANDISING,
            'expectedSorting' => self::MERCHANDISING,
        ];
    }

    /**
     * @param list<string> $expectedErrors
     * @param bool|null $merchandisingOffered null when not checked
     */
    #[DataProvider('shopwareSearchScenarios')]
    public function testShopwareSearchIsProcessedOnce(
        bool $nostoHandles,
        bool $repositoryFails,
        array $expectedErrors,
        int $expectedImpressions,
        ?bool $merchandisingOffered,
        ?string $order = null,
        ?string $expectedSorting = null,
    ): void {
        $run = $this->runSearch(
            nostoHandles: $nostoHandles,
            nostoProductIds: $repositoryFails ? ['p1', 'p2'] : [],
            repositoryFails: $repositoryFails,
            expectCoreRouteCall: true,
            defaultSorting: 'name-asc',
            nostoSortingPriority: null,
            order: $order,
        );

        self::assertSame($expectedErrors, $run['errors']);
        self::assertSame($expectedImpressions, $run['impressions']);
        $result = $run['response']->getListingResult();
        self::assertSame(2, $result->getPage());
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
    }

    /**
     * Runs one search request and asserts that the processors and the result event ran once.
     *
     * @param list<string> $nostoProductIds
     *
     * @return array{response: ProductSearchRouteResponse, errors: list<string>, impressions: int}
     */
    private function runSearch(
        bool $nostoHandles,
        array $nostoProductIds,
        bool $repositoryFails,
        bool $expectCoreRouteCall,
        string $defaultSorting,
        ?int $nostoSortingPriority,
        ?string $order = null,
        ?string $listingDefaultSorting = null,
    ): array {
        // $defaultSorting is the search default; the listing default is the same unless given
        $listingDefaultSorting ??= $defaultSorting;
        $processor = new CountingListingProcessor(
            $nostoProductIds,
            self::ALL_SORTINGS,
            // Page 2 of 24 products, as Nosto requested it
            $nostoProductIds !== [] ? new Pagination(24, 24, 100) : null,
            $listingDefaultSorting,
            $defaultSorting,
        );

        $coreRoute = $this->createMock(AbstractProductSearchRoute::class);
        $coreRoute->expects($expectCoreRouteCall ? self::once() : self::never())
            ->method('load')
            ->willReturnCallback(
                static fn (Request $request, SalesChannelContext $context, Criteria $criteria) => new ProductSearchRouteResponse(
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
        $nostoRoute = $this->createNostoRoute(
            $coreRoute,
            $logger,
            $repositoryFails,
            $defaultSorting,
            $listingDefaultSorting,
            $nostoSortingPriority,
        );

        $dispatcher = new EventDispatcher();
        $resultEvents = 0;
        $dispatcher->addListener(ProductSearchResultEvent::class, static function () use (&$resultEvents): void {
            ++$resultEvents;
        });
        $subscriber = $this->getMockBuilder(ProductListingResultSubscriber::class)
            ->setConstructorArgs([$this->createMock(ConfigProvider::class)])
            ->onlyMethods(['onProductSearchResult'])
            ->getMock();
        $subscriber->expects(self::once())->method('onProductSearchResult');
        $dispatcher->addSubscriber($subscriber);

        $route = new ResolvedCriteriaProductSearchRoute(
            $nostoRoute,
            $dispatcher,
            $this->createRegistry(),
            $this->createCriteriaBuilder(),
            new CompositeListingProcessor([$processor]),
        );

        $request = Request::create('/search', 'GET', array_filter([
            'search' => 'shirt',
            'p' => 2,
            'order' => $order,
        ], static fn (mixed $value): bool => $value !== null));
        $request->cookies->set('nosto-integration-allowed', '1');
        $request->cookies->set('nosto-track', '1');
        $request->cookies->set('2c_cId', 'visitor-id');
        $response = $route->load($request, $this->createContext($nostoHandles), new Criteria());

        self::assertSame(1, $processor->prepareCalls, 'prepare() must run once');
        self::assertSame(1, $processor->processCalls, 'process() must run once');
        self::assertSame(1, $resultEvents, 'ProductSearchResultEvent must be dispatched once');
        self::assertSame('shirt', $response->getListingResult()->getCurrentFilter('search'));

        return [
            'response' => $response,
            'errors' => $logger->errors,
            'impressions' => $logger->skippedImpressions,
        ];
    }

    private function createNostoRoute(
        AbstractProductSearchRoute $coreRoute,
        AbstractLogger $logger,
        bool $repositoryFails,
        string $defaultSorting,
        string $listingDefaultSorting,
        ?int $nostoSortingPriority,
    ): ProductSearchRoute {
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
        $configProvider->method('getCustomerDataMode')->willReturn(CustomerDataMode::RELY_ON_COOKIE);
        // No app token: the search impression is skipped and logged, so no Nosto API call is made.
        $configProvider->method('getAppToken')->willReturn('');

        $sortingHandlerService = $this->createMock(SortingHandlerService::class);
        $sortingHandlerService->method('getDefaultSortingKey')->willReturnCallback(
            static fn (string $key): ?string => match ($key) {
                'core.listing.defaultSearchResultSorting' => $defaultSorting,
                'core.listing.defaultSorting' => $listingDefaultSorting,
                default => null,
            },
        );
        $sortingHandlerService->method('getNostoSortingPriority')->willReturn($nostoSortingPriority);

        return new ProductSearchRoute(
            $coreRoute,
            $this->createMock(ProductSearchBuilderInterface::class),
            $productRepository,
            $configProvider,
            $logger,
            $sortingHandlerService,
            $this->createMock(Account\Provider::class),
            $this->createMock(ProductIdentifierResolver::class),
            new DeferredAnalyticsDispatcher($logger),
        );
    }

    private function createRegistry(): DefinitionInstanceRegistry
    {
        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->method('getByEntityName')->willReturn($this->createMock(ProductDefinition::class));

        return $registry;
    }

    private function createCriteriaBuilder(): RequestCriteriaBuilder
    {
        $criteriaBuilder = $this->createMock(RequestCriteriaBuilder::class);
        $criteriaBuilder->method('handleRequest')->willReturnArgument(1);

        return $criteriaBuilder;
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

            /**
             * Impressions skipped for the missing app token, i.e. how often an impression was sent.
             */
            public int $skippedImpressions = 0;

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $message = (string) $message;
                if (str_contains($message, 'No app token found')) {
                    ++$this->skippedImpressions;
                } else {
                    $this->errors[] = $message;
                }
            }
        };
    }
}
