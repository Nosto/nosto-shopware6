<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Search\Request;

use Monolog\Logger;
use Nosto\Operation\Search\SearchOperation;
use Nosto\Result\Graphql\Search\SearchResult;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Throwable;

/**
 * Caches the facets-only search response. Of the visitor's session params only the segments
 * go into the key, since merchandising rules can target them. Responses with errors are
 * never stored, and unusual requests (long search terms, many filter values, odd A/B test
 * input) skip the cache so random input cannot fill it.
 */
class FacetResponseCache
{
    public const CACHE_PREFIX = 'nosto_integration_facets_';

    public const TTL_SECONDS = 300;

    public const MAX_QUERY_LENGTH = 100;

    public const MAX_FILTER_VALUES = 20;

    public const MAX_AB_TESTS = 10;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @return array{0: string, 1: SearchResult} same shape as SearchOperation::executeSw()
     */
    public function fetch(SearchOperation $searchOperation): array
    {
        if (!$this->isCacheable($searchOperation->getVariables())) {
            return $searchOperation->executeSw();
        }

        try {
            $item = $this->cache->getItem($this->buildKey($searchOperation));
        } catch (Throwable $e) {
            $this->logger->warning(sprintf('Facet cache unavailable: %s', $e->getMessage()));

            return $searchOperation->executeSw();
        }

        if ($item->isHit() && is_string($raw = $item->get()) && $result = $this->toSearchResult($raw)) {
            return [$raw, $result];
        }

        $response = $searchOperation->executeSw();
        $this->save($item, $response[0]);

        return $response;
    }

    private function buildKey(SearchOperation $searchOperation): string
    {
        $variables = $searchOperation->getVariables();
        $variables['sessionSegments'] = $variables['sessionParams']['segments'] ?? [];
        unset($variables['sessionParams']);

        return self::CACHE_PREFIX . hash(
            'sha256',
            json_encode([$searchOperation->getQuery(), $variables], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function isCacheable(array $variables): bool
    {
        $query = $variables['query'] ?? null;
        if (is_string($query) && mb_strlen($query) > self::MAX_QUERY_LENGTH) {
            return false;
        }

        $filterValues = 0;
        foreach ($variables['filter'] ?? [] as $filter) {
            $values = $filter['value'] ?? null;
            $filterValues += is_array($values) ? max(1, count($values)) : 1;
        }
        if ($filterValues > self::MAX_FILTER_VALUES) {
            return false;
        }

        return $this->hasValidAbTests($variables['abTests'] ?? null);
    }

    /**
     * The A/B test input comes from a cookie, so only the shape this plugin writes is accepted.
     */
    private function hasValidAbTests(mixed $abTests): bool
    {
        if ($abTests === null || $abTests === []) {
            return true;
        }

        if (!is_array($abTests) || !array_is_list($abTests) || count($abTests) > self::MAX_AB_TESTS) {
            return false;
        }

        foreach ($abTests as $abTest) {
            if (!is_string($abTest['id'] ?? null) || !is_string($abTest['activeVariation']['id'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function toSearchResult(string $raw): ?SearchResult
    {
        $search = json_decode($raw)->data->search ?? null;

        return $search instanceof \stdClass ? new SearchResult($search) : null;
    }

    private function save(CacheItemInterface $item, mixed $raw): void
    {
        // The SDK accepts a response with GraphQL errors when products were found, so a
        // partial facet list could otherwise be served to every visitor until it expires.
        if (!is_string($raw) || isset(json_decode($raw)->errors)) {
            return;
        }

        try {
            $item->set($raw);
            $item->expiresAfter(self::TTL_SECONDS);
            $this->cache->save($item);
        } catch (Throwable $e) {
            $this->logger->warning(sprintf('Could not store facet response in cache: %s', $e->getMessage()));
        }
    }
}
