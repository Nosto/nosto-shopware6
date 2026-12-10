<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Search\Request;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Nosto\NostoException;
use Nosto\NostoIntegration\Search\Request\FacetResponseCache;
use Nosto\Operation\Search\SearchOperation;
use Nosto\Result\Graphql\Search\SearchResult;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class FacetResponseCacheTest extends TestCase
{
    private const RAW_RESPONSE = '{"data":{"search":{"query":"shoes","products":{"hits":[],"total":5}}}}';

    private ArrayAdapter $pool;

    private TestHandler $logHandler;

    protected function setUp(): void
    {
        $this->pool = new ArrayAdapter();
        $this->logHandler = new TestHandler();
    }

    private function cache(?CacheItemPoolInterface $pool = null): FacetResponseCache
    {
        return new FacetResponseCache($pool ?? $this->pool, new Logger('test', [$this->logHandler]));
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function operation(array $variables = []): SearchOperation&MockObject
    {
        $operation = $this->createMock(SearchOperation::class);
        $operation->method('getQuery')->willReturn('query ($size: Int) { search { products { total } } }');
        $operation->method('getVariables')->willReturn(array_merge([
            'accountId' => 'test-account',
            'query' => 'shoes',
            'size' => 0,
            'filter' => [],
            'sessionParams' => [
                'segments' => ['segment-1'],
                'products' => [
                    'personalizationBoost' => [[
                        'field' => 'brand',
                        'value' => ['Nike'],
                        'weight' => 0.5,
                    ]],
                ],
            ],
        ], $variables));

        return $operation;
    }

    /**
     * @param list<array{id: string, activeVariation: array{id: string}}>|null $abTests A/B assignments in the response
     * @return array{0: string, 1: SearchResult}
     */
    private function nostoResponse(?array $abTests = null): array
    {
        $raw = self::RAW_RESPONSE;
        if ($abTests !== null) {
            $data = json_decode($raw, true);
            $data['data']['search']['abTests'] = $abTests;
            $raw = json_encode($data, JSON_THROW_ON_ERROR);
        }

        return [$raw, new SearchResult(json_decode($raw)->data->search)];
    }

    /**
     * @return list<array{id: string, activeVariation: array{id: string}}>
     */
    private static function abTests(string ...$variations): array
    {
        $abTests = [];
        foreach ($variations as $index => $variation) {
            $abTests[] = [
                'id' => 'test-' . $index,
                'activeVariation' => [
                    'id' => $variation,
                ],
            ];
        }

        return $abTests;
    }

    public function testMissCallsNostoAndReturnsItsResponse(): void
    {
        $operation = $this->operation();
        $response = $this->nostoResponse();
        $operation->expects(self::once())->method('executeSw')->willReturn($response);

        self::assertSame($response, $this->cache()->fetch($operation));
    }

    public function testHitReturnsCachedResponseWithoutCallingNosto(): void
    {
        $first = $this->operation();
        $first->method('executeSw')->willReturn($this->nostoResponse());
        $this->cache()->fetch($first);

        $second = $this->operation();
        $second->expects(self::never())->method('executeSw');
        [$raw, $result] = $this->cache()->fetch($second);

        self::assertSame(self::RAW_RESPONSE, $raw);
        self::assertSame('shoes', $result->getQuery());
        self::assertSame(5, $result->getProducts()->getTotal());
    }

    public function testFailedCallIsNotCached(): void
    {
        $failing = $this->operation();
        $failing->method('executeSw')->willThrowException(new NostoException('no valid region found'));
        try {
            $this->cache()->fetch($failing);
            self::fail('The Nosto error must reach the caller.');
        } catch (NostoException) {
        }

        $retry = $this->operation();
        $retry->expects(self::once())->method('executeSw')->willReturn($this->nostoResponse());
        $this->cache()->fetch($retry);
    }

    public function testPartialGraphqlErrorIsNotCached(): void
    {
        $raw = '{"errors":[{"message":"facets failed"}],"data":{"search":{"products":{"hits":[],"total":5}}}}';
        $failing = $this->operation();
        $failing->method('executeSw')->willReturn([$raw, new SearchResult(json_decode($raw)->data->search)]);
        $this->cache()->fetch($failing);

        $retry = $this->operation();
        $retry->expects(self::once())->method('executeSw')->willReturn($this->nostoResponse());
        $this->cache()->fetch($retry);
    }

    public function testPersonalizationBoostDoesNotChangeTheCacheKey(): void
    {
        $first = $this->operation();
        $first->method('executeSw')->willReturn($this->nostoResponse());
        $this->cache()->fetch($first);

        $otherAffinities = $this->operation([
            'sessionParams' => [
                'segments' => ['segment-1'],
                'products' => [
                    'personalizationBoost' => [],
                ],
            ],
        ]);
        $otherAffinities->expects(self::never())->method('executeSw');
        $this->cache()->fetch($otherAffinities);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function requestVariantProvider(): iterable
    {
        yield 'other segments' => [[
            'sessionParams' => [
                'segments' => ['segment-2'],
            ],
        ]];
        yield 'other top-level segments' => [[
            'segments' => ['segment-9'],
        ]];
        yield 'no session params' => [[
            'sessionParams' => null,
        ]];
        yield 'other account' => [[
            'accountId' => 'other-account',
        ]];
        yield 'other query' => [[
            'query' => 'boots',
        ]];
        yield 'other category' => [[
            'categoryPath' => '/Shoes',
        ]];
        yield 'other selected filters' => [[
            'filter' => [[
                'field' => 'brand',
                'value' => ['Nike'],
            ]],
        ]];
        yield 'other currency' => [[
            'currency' => 'USD',
        ]];
        yield 'other a/b tests' => [[
            'abTests' => [[
                'id' => 'test-1',
                'activeVariation' => [
                    'id' => 'v2',
                ],
            ]],
        ]];
    }

    /**
     * @param array<string, mixed> $variables
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('requestVariantProvider')]
    public function testDifferentRequestUsesItsOwnCacheEntry(array $variables): void
    {
        $first = $this->operation();
        $first->method('executeSw')->willReturn($this->nostoResponse());
        $this->cache()->fetch($first);

        $other = $this->operation($variables);
        $other->expects(self::once())->method('executeSw')->willReturn($this->nostoResponse());
        $this->cache()->fetch($other);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function uncacheableRequestProvider(): iterable
    {
        yield 'search term too long' => [[
            'query' => str_repeat('a', FacetResponseCache::MAX_QUERY_LENGTH + 1),
        ]];
        yield 'too many filter values' => [[
            'filter' => [[
                'field' => 'brand',
                'value' => array_map('strval', range(1, FacetResponseCache::MAX_FILTER_VALUES + 1)),
            ]],
        ]];
        yield 'too many a/b tests' => [[
            'abTests' => array_fill(0, FacetResponseCache::MAX_AB_TESTS + 1, [
                'id' => 'test-1',
                'activeVariation' => [
                    'id' => 'v1',
                ],
            ]),
        ]];
        yield 'a/b test without variation id' => [[
            'abTests' => [[
                'id' => 'test-1',
                'activeVariation' => [],
            ]],
        ]];
        yield 'a/b tests not a list' => [[
            'abTests' => [
                'id' => 'test-1',
            ],
        ]];
        yield 'price range filter' => [[
            'filter' => [[
                'field' => 'price',
                'range' => [
                    'gt' => '10',
                ],
            ]],
        ]];
    }

    /**
     * @param array<string, mixed> $variables
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('uncacheableRequestProvider')]
    public function testUnusualRequestIsNotCached(array $variables): void
    {
        $response = $this->nostoResponse();
        foreach ([1, 2] as $attempt) {
            $operation = $this->operation($variables);
            $operation->expects(self::once())->method('executeSw')->willReturn($response);
            self::assertSame($response, $this->cache()->fetch($operation));
        }
    }

    public function testRequestAtTheLimitsIsCached(): void
    {
        $variables = [
            'query' => str_repeat('a', FacetResponseCache::MAX_QUERY_LENGTH),
            'filter' => [[
                'field' => 'brand',
                'value' => array_map('strval', range(1, FacetResponseCache::MAX_FILTER_VALUES)),
            ]],
            'abTests' => self::abTests(...array_fill(0, FacetResponseCache::MAX_AB_TESTS, 'v1')),
        ];
        $first = $this->operation($variables);
        $first->method('executeSw')->willReturn($this->nostoResponse($variables['abTests']));
        $this->cache()->fetch($first);

        $second = $this->operation($variables);
        $second->expects(self::never())->method('executeSw');
        $this->cache()->fetch($second);
    }

    /**
     * @return iterable<string, array{?list<array<string, mixed>>, list<array<string, mixed>>}>
     */
    public static function abAssignmentChangeProvider(): iterable
    {
        yield 'new shopper gets assigned' => [null, self::abTests('v1')];
        yield 'assignment changed' => [self::abTests('v1'), self::abTests('v2')];
        yield 'test added' => [self::abTests('v1'), self::abTests('v1', 'v1')];
    }

    /**
     * @param list<array<string, mixed>>|null $requestAbTests
     * @param list<array<string, mixed>> $responseAbTests
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('abAssignmentChangeProvider')]
    public function testResponseWithChangedAbAssignmentIsNotCached(?array $requestAbTests, array $responseAbTests): void
    {
        // The facets belong to the variation Nosto picked, so they must not be served to
        // shoppers who would get a different one.
        $variables = [
            'abTests' => $requestAbTests,
        ];
        foreach ([1, 2] as $attempt) {
            $operation = $this->operation($variables);
            $operation->expects(self::once())->method('executeSw')->willReturn($this->nostoResponse($responseAbTests));
            $this->cache()->fetch($operation);
        }
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, list<array<string, mixed>>}>
     */
    public static function knownAbAssignmentProvider(): iterable
    {
        yield 'same assignment in another order' => [
            array_reverse(self::abTests('v1', 'v2')),
            self::abTests('v1', 'v2'),
        ];
        // The cookie keeps a test after it ends, so Nosto leaving it out must not block the cache.
        yield 'one test ended' => [self::abTests('v1', 'v1'), self::abTests('v1')];
        yield 'all tests ended' => [self::abTests('v1'), []];
    }

    /**
     * @param list<array<string, mixed>> $requestAbTests
     * @param list<array<string, mixed>> $responseAbTests
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('knownAbAssignmentProvider')]
    public function testResponseWithOnlyKnownAbAssignmentsIsCached(array $requestAbTests, array $responseAbTests): void
    {
        $variables = [
            'abTests' => $requestAbTests,
        ];
        $first = $this->operation($variables);
        $first->method('executeSw')->willReturn($this->nostoResponse($responseAbTests));
        $this->cache()->fetch($first);

        $second = $this->operation($variables);
        $second->expects(self::never())->method('executeSw');
        $this->cache()->fetch($second);
    }

    public function testCacheBackendFailureFallsBackToNosto(): void
    {
        $brokenPool = $this->createMock(CacheItemPoolInterface::class);
        $brokenPool->method('getItem')->willThrowException(new \RuntimeException('cache down'));
        $operation = $this->operation();
        $response = $this->nostoResponse();
        $operation->expects(self::once())->method('executeSw')->willReturn($response);

        self::assertSame($response, $this->cache($brokenPool)->fetch($operation));
        self::assertTrue($this->logHandler->hasWarningThatContains('cache down'));
    }
}
