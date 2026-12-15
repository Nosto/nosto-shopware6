<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Search\Request\Handler;

use Monolog\Logger;
use Nosto\Model\Signup\Account;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Nosto\NostoIntegration\Search\Request\FacetResponseCache;
use Nosto\NostoIntegration\Search\Request\Handler\AbstractRequestHandler;
use Nosto\NostoIntegration\Search\Request\Handler\SortingHandlerService;
use Nosto\NostoIntegration\Service\FilterPayloadService;
use Nosto\Operation\Search\SearchOperation;
use Nosto\Result\Graphql\Search\SearchResult;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;

final class FacetsRequestCachingTest extends TestCase
{
    private const RAW_RESPONSE = '{"data":{"search":{"products":{"hits":[{"productId":"1"}],"total":1},'
        . '"abTests":[{"id":"test-1","activeVariation":{"id":"v1"}}]}}}';

    private AbstractRequestHandler $handler;

    protected function setUp(): void
    {
        $logger = new Logger('test');
        $args = [
            $this->createMock(ConfigProvider::class),
            $this->createMock(SortingHandlerService::class),
            $logger,
            $this->createMock(FilterPayloadService::class),
            new FacetResponseCache(new ArrayAdapter(), $logger),
        ];
        $this->handler = new class(...$args) extends AbstractRequestHandler {
            public ?SearchOperation $operation = null;

            public function sendRequest(
                Request $request,
                Criteria $criteria,
                SalesChannelContext $context,
                ?int $limit = null,
            ): SearchResult {
                return $this->executeRequest($request, $this->operation, $limit);
            }

            public function paginate(Criteria $criteria, SearchOperation $searchOperation, ?int $limit): void
            {
                $this->setPaginationParams($criteria, $searchOperation, $limit);
            }
        };
    }

    private function operation(int $expectedCalls, string $rawResponse = self::RAW_RESPONSE): SearchOperation&MockObject
    {
        $operation = $this->createMock(SearchOperation::class);
        $operation->method('getQuery')->willReturn('query { search { products { total } } }');
        $operation->method('getVariables')->willReturn([
            'accountId' => 'test-account',
            'query' => 'shoes',
            'filter' => [],
            'sessionParams' => [],
            // Same assignment as in the response: a returning shopper.
            'abTests' => [[
                'id' => 'test-1',
                'activeVariation' => [
                    'id' => 'v1',
                ],
            ]],
        ]);
        $operation->expects(self::exactly($expectedCalls))->method('executeSw')->willReturn([
            $rawResponse,
            new SearchResult(json_decode($rawResponse)->data->search),
        ]);

        return $operation;
    }

    private function send(?int $limit, bool $enabled = true): Request
    {
        $request = new Request();
        if ($enabled) {
            $this->enableDiagnostics($request);
        }

        $this->handler->sendRequest(
            $request,
            new Criteria(),
            $this->createMock(SalesChannelContext::class),
            $limit,
        );

        return $request;
    }

    public function testResultsRequestIsNeverCached(): void
    {
        $this->handler->operation = $this->operation(2);

        $first = $this->send(null);
        $this->send(null);

        self::assertArrayHasKey('search', ListingDiagnostics::requestTimings($first));
        self::assertSame([
            'hit_count' => 1,
            'hits_with_product_id' => 0,
        ], $first->attributes->get(ListingDiagnostics::PRODUCT_COUNTS));
        self::assertFalse($first->attributes->has(ListingDiagnostics::FACET_SOURCE));
        self::assertSame('nosto-success', $first->attributes->get(ListingDiagnostics::LISTING_OUTCOME));
    }

    public function testFilterEndpointReportsHitsFromEachLiveResponse(): void
    {
        $request = new Request();
        $this->enableDiagnostics($request);
        $request->attributes->set(ListingDiagnostics::FACET_REQUEST, true);
        $context = $this->createMock(SalesChannelContext::class);

        $this->handler->operation = $this->operation(
            1,
            '{"data":{"search":{"products":{"hits":[{"customFields":[{"key":"productid","value":"demo-id"}]},{}]}}}}',
        );
        $this->handler->sendRequest($request, new Criteria(), $context);

        self::assertArrayHasKey('facet', ListingDiagnostics::requestTimings($request));
        self::assertFalse($request->attributes->has(ListingDiagnostics::LISTING_OUTCOME));
        self::assertSame([
            'hit_count' => 2,
            'hits_with_product_id' => 1,
        ], $request->attributes->get(ListingDiagnostics::PRODUCT_COUNTS));

        $this->handler->operation = $this->operation(1, '{"data":{"search":{"products":{"hits":[]}}}}');
        $this->handler->sendRequest($request, new Criteria(), $context);

        self::assertSame([
            'hit_count' => 0,
            'hits_with_product_id' => 0,
        ], $request->attributes->get(ListingDiagnostics::PRODUCT_COUNTS));
    }

    public function testFailedResultsCallReportsNostoError(): void
    {
        $request = new Request();
        $this->enableDiagnostics($request);
        $operation = $this->createMock(SearchOperation::class);
        $operation->expects(self::once())->method('executeSw')->willThrowException(
            new RuntimeException('Request failed'),
        );
        $this->handler->operation = $operation;

        $this->handler->fetchResults($request, new Criteria(), $this->createMock(SalesChannelContext::class));
        self::assertFalse($request->attributes->has(ListingDiagnostics::LISTING_SOURCE));
        self::assertSame('nosto-error', $request->attributes->get(ListingDiagnostics::LISTING_OUTCOME));
        self::assertArrayHasKey('search', ListingDiagnostics::requestTimings($request));
        self::assertFalse($request->attributes->has(ListingDiagnostics::PRODUCT_COUNTS));
    }

    public function testDisablingDiagnosticsDoesNotChangeFacetCache(): void
    {
        $this->handler->operation = $this->operation(1);

        $this->send(AbstractRequestHandler::FACETS_ONLY_LIMIT, enabled: false);
        $request = $this->send(AbstractRequestHandler::FACETS_ONLY_LIMIT, enabled: false);

        self::assertFalse(ListingDiagnostics::hasMeasurements($request));
        self::assertSame([], ListingDiagnostics::requestTimings($request));
        self::assertFalse($request->attributes->has(ListingDiagnostics::FACET_SOURCE));
        self::assertTrue($request->attributes->get('isInitialSearch'));
    }

    public function testHandlerWithoutCacheStillCallsNosto(): void
    {
        $args = [
            $this->createMock(ConfigProvider::class),
            $this->createMock(SortingHandlerService::class),
            new Logger('test'),
            $this->createMock(FilterPayloadService::class),
        ];
        $handler = new class(...$args) extends AbstractRequestHandler {
            public ?SearchOperation $operation = null;

            public function sendRequest(
                Request $request,
                Criteria $criteria,
                SalesChannelContext $context,
                ?int $limit = null,
            ): SearchResult {
                return $this->executeRequest($request, $this->operation, $limit);
            }
        };
        $handler->operation = $this->operation(2);
        $this->handler = $handler;

        $this->send(AbstractRequestHandler::FACETS_ONLY_LIMIT);
        $this->send(AbstractRequestHandler::FACETS_ONLY_LIMIT);
    }

    public function testFacetsOnlyRequestIsServedFromCacheAfterWarmUp(): void
    {
        $this->handler->operation = $this->operation(1);

        $first = $this->send(AbstractRequestHandler::FACETS_ONLY_LIMIT);
        $request = $this->send(AbstractRequestHandler::FACETS_ONLY_LIMIT);

        self::assertSame('nosto-api', $first->attributes->get(ListingDiagnostics::FACET_SOURCE));
        self::assertSame('nosto-cache', $request->attributes->get(ListingDiagnostics::FACET_SOURCE));
        self::assertArrayHasKey('facet', ListingDiagnostics::requestTimings($request));
        self::assertFalse($request->attributes->has(ListingDiagnostics::LISTING_OUTCOME));
        self::assertFalse($request->attributes->has(ListingDiagnostics::PRODUCT_COUNTS));

        // A cache hit must keep the same side effects as a live Nosto response.
        self::assertTrue($request->attributes->get('isInitialSearch'));
        self::assertSame(
            [],
            json_decode($request->attributes->get('nostoAPIResult'))->data->search->products->hits,
        );
        self::assertNotNull($request->attributes->get('setNostoAbTestsCookie'));
    }

    /**
     * @return iterable<string, array{?int, int}>
     */
    public static function pageOffsetProvider(): iterable
    {
        yield 'facets-only request ignores the page' => [AbstractRequestHandler::FACETS_ONLY_LIMIT, 0];
        yield 'results request keeps the page' => [null, 24];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pageOffsetProvider')]
    public function testPageOffsetIsOnlySentForResults(?int $limit, int $expectedFrom): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(24);
        $criteria->setOffset(24);
        $operation = new SearchOperation(new Account('test-account'));

        $this->handler->paginate($criteria, $operation, $limit);

        // Facets do not depend on the page, so every page shares one cached facet response.
        self::assertSame($expectedFrom, $operation->getVariables()['from']);
    }

    private function enableDiagnostics(Request $request): void
    {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isEnabledListingDiagnosticsHeaders')->willReturn(true);
        ListingDiagnostics::initialize($request, $configProvider, $this->createMock(SalesChannelContext::class));
    }
}
