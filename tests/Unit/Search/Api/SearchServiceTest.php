<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Search\Api;

use Monolog\Logger;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Helper\ProductHelper;
use Nosto\NostoIntegration\Search\Api\PaginationService;
use Nosto\NostoIntegration\Search\Api\SearchService;
use Nosto\NostoIntegration\Search\Request\Handler\SearchRequestHandler;
use Nosto\NostoIntegration\Search\Request\Handler\SortingHandlerService;
use Nosto\NostoIntegration\Search\Response\GraphQL\Filter\RatingFilter;
use Nosto\NostoIntegration\Service\FilterPayloadService;
use Nosto\Result\Graphql\Search\SearchResult;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

final class SearchServiceTest extends TestCase
{
    public function testFilterRequestUsesFacetsOnlyRequest(): void
    {
        $handler = new class() extends SearchRequestHandler {
            public ?int $limit = null;

            public int $calls = 0;

            public function __construct()
            {
            }

            public function sendRequest(
                Request $request,
                Criteria $criteria,
                SalesChannelContext $context,
                ?int $limit = null,
            ): SearchResult {
                ++$this->calls;
                $this->limit = $limit;

                return new SearchResult(json_decode('{"products":{"facets":[]}}'));
            }
        };
        $configProvider = $this->createMock(ConfigProvider::class);
        $sortingHandlerService = $this->createMock(SortingHandlerService::class);
        $categoryRepository = $this->createMock(EntityRepository::class);
        $filterPayloadService = $this->createMock(FilterPayloadService::class);
        $filterPayloadService
            ->expects(self::once())
            ->method('markInitialFilterContext');
        $service = new FilterOnlySearchService(
            $configProvider,
            new PaginationService(),
            $sortingHandlerService,
            new Logger('test'),
            $categoryRepository,
            $filterPayloadService,
            $handler,
        );
        $criteria = new Criteria();

        $service->doFilter(
            Request::create('/search?search=shoes'),
            $criteria,
            $this->createMock(SalesChannelContext::class),
        );

        self::assertSame(0, $handler->limit);
        self::assertSame(1, $handler->calls);
        self::assertTrue($criteria->hasExtension('nostoAvailableFilters'));
        self::assertTrue($criteria->hasExtension('nostoFilters'));
        self::assertTrue($criteria->hasExtension('nostoFilterMapping'));
    }

    public function testFilterRequestReusesStoredInitialFacets(): void
    {
        $handler = new class() extends SearchRequestHandler {
            public int $calls = 0;

            public function __construct()
            {
            }

            public function sendRequest(
                Request $request,
                Criteria $criteria,
                SalesChannelContext $context,
                ?int $limit = null,
            ): SearchResult {
                ++$this->calls;

                return new SearchResult(json_decode('{"products":{"facets":[]}}'));
            }
        };
        $payload = '{"data":{"search":{"products":{"facets":[]}}}}';
        if (function_exists('gzcompress')) {
            $payload = base64_encode(gzcompress($payload, 9));
        }
        $filterPayloadService = $this->createMock(FilterPayloadService::class);
        $filterPayloadService->method('resolveInitialFilterPayload')->willReturn($payload);
        $service = $this->service($handler, $filterPayloadService);
        $criteria = new Criteria();

        $service->doFilter(
            Request::create('/search?search=shoes'),
            $criteria,
            $this->createMock(SalesChannelContext::class),
        );

        self::assertSame(0, $handler->calls);
        self::assertTrue($criteria->hasExtension('nostoAvailableFilters'));
        self::assertTrue($criteria->hasExtension('nostoFilters'));
        self::assertTrue($criteria->hasExtension('nostoFilterMapping'));
    }

    public function testSelectedFilterKeepsStoredFullFacetsSeparateFromAvailableFacets(): void
    {
        $handler = new class() extends SearchRequestHandler {
            public function __construct()
            {
            }

            public function sendRequest(
                Request $request,
                Criteria $criteria,
                SalesChannelContext $context,
                ?int $limit = null,
            ): SearchResult {
                return new SearchResult(json_decode(
                    '{"products":{"facets":[{"id":"price","name":"Price","field":"price","type":"stats","min":0,"max":100}]}}',
                ));
            }
        };
        $payload = $this->payload(
            '{"data":{"search":{"products":{"facets":[{"id":"brand","name":"Brand","field":"brand","type":"terms","data":[]}]}}}}',
        );
        $filterPayloadService = $this->createMock(FilterPayloadService::class);
        $filterPayloadService->method('resolveInitialFilterPayload')->willReturn($payload);
        $criteria = new Criteria();

        $this->service($handler, $filterPayloadService)->doFilter(
            Request::create('/search?search=shoes&brand=nike'),
            $criteria,
            $this->createMock(SalesChannelContext::class),
        );

        $allFilters = $criteria->getExtension('nostoFilters');
        $availableFilters = $criteria->getExtension('nostoAvailableFilters');
        $filterMapping = $criteria->getExtension('nostoFilterMapping');
        self::assertNotNull($allFilters->getFilter('brand'));
        self::assertNotNull($availableFilters->getFilter('price'));
        self::assertSame('brand', $filterMapping->getMapping('brand'));
        self::assertSame('price', $filterMapping->getMapping('price'));
    }

    public function testStoredRatingFacetUsesTheLiveRatingFilterParser(): void
    {
        $filters = ProductHelper::convertJsonToFilter($this->payload(
            '{"data":{"search":{"products":{"facets":[{"id":"rating","name":"Rating","field":"ratingValue","type":"stats","min":0,"max":4.2}]}}}}',
        ));

        $filter = $filters->getFilter('rating');
        self::assertInstanceOf(RatingFilter::class, $filter);
        self::assertSame(5.0, $filter->getMaxPoints());
    }

    private function payload(string $payload): string
    {
        return function_exists('gzcompress') ? base64_encode(gzcompress($payload, 9)) : $payload;
    }

    private function service(
        SearchRequestHandler $handler,
        FilterPayloadService $filterPayloadService,
    ): FilterOnlySearchService {
        return new FilterOnlySearchService(
            $this->createMock(ConfigProvider::class),
            new PaginationService(),
            $this->createMock(SortingHandlerService::class),
            new Logger('test'),
            $this->createMock(EntityRepository::class),
            $filterPayloadService,
            $handler,
        );
    }
}

final class FilterOnlySearchService extends SearchService
{
    public function __construct(
        ConfigProvider $configProvider,
        PaginationService $paginationService,
        SortingHandlerService $sortingHandlerService,
        Logger $logger,
        EntityRepository $categoryRepository,
        FilterPayloadService $filterPayloadService,
        private readonly SearchRequestHandler $handler,
    ) {
        parent::__construct(
            $configProvider,
            $paginationService,
            $sortingHandlerService,
            $logger,
            $categoryRepository,
            $filterPayloadService,
        );
    }

    protected function allowRequest(Request $request, SalesChannelContext $context): bool
    {
        return true;
    }

    protected function buildSearchRequestHandler(): SearchRequestHandler
    {
        return $this->handler;
    }
}
