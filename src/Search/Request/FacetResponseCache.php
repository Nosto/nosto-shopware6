<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Search\Request;

use Monolog\Logger;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Nosto\Operation\Search\SearchOperation;
use Nosto\Result\Graphql\Search\SearchResult;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * Caches the facets-only search response. Of the visitor's session params only the segments
 * go into the key, since merchandising rules can target them. Responses with errors or with
 * an A/B assignment the request did not have are never stored. Requests with long search
 * terms, many filter values, range filters or odd A/B test input skip the cache, which limits
 * how much random input can add to it. Each new search term still adds an entry until it expires.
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
    public function fetch(SearchOperation $searchOperation, ?Request $request = null): array
    {
        $variables = $searchOperation->getVariables();
        if (!$this->isCacheable($variables)) {
            return $searchOperation->executeSw();
        }

        try {
            $item = $this->cache->getItem($this->buildKey($searchOperation));
        } catch (Throwable $e) {
            $this->logger->warning(sprintf('Facet cache unavailable: %s', $e->getMessage()));

            return $searchOperation->executeSw();
        }

        if ($item->isHit() && is_string($raw = $item->get()) && $result = $this->toSearchResult($raw)) {
            ListingDiagnostics::recordSource($request, ListingDiagnostics::FACET_SOURCE, 'nosto-cache');

            return [$raw, $result];
        }

        $response = $searchOperation->executeSw();
        $this->save($item, $response[0], $variables['abTests'] ?? null);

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
            // Range bounds come from free input such as a price slider, so each one would be a new entry.
            if (isset($filter['range'])) {
                return false;
            }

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
        if ($abTests === null) {
            return true;
        }

        $assignments = $this->abAssignments($abTests);

        return $assignments !== null && count($assignments) <= self::MAX_AB_TESTS;
    }

    private function toSearchResult(string $raw): ?SearchResult
    {
        $search = json_decode($raw)->data->search ?? null;

        return $search instanceof \stdClass ? new SearchResult($search) : null;
    }

    /**
     * A/B assignments as a list of encoded test and variation id pairs.
     *
     * @return list<string>|null null when the input is not a list of tests with string ids
     */
    private function abAssignments(mixed $abTests): ?array
    {
        if (!is_array($abTests) || !array_is_list($abTests)) {
            return null;
        }

        $assignments = [];
        foreach ($abTests as $abTest) {
            $id = $abTest['id'] ?? null;
            $variationId = $abTest['activeVariation']['id'] ?? null;
            if (!is_string($id) || !is_string($variationId)) {
                return null;
            }
            $assignments[] = json_encode([$id, $variationId], JSON_THROW_ON_ERROR);
        }

        return $assignments;
    }

    private function save(CacheItemInterface $item, mixed $raw, mixed $requestAbTests): void
    {
        $response = is_string($raw) ? json_decode($raw, true) : null;

        // The SDK accepts a response with GraphQL errors when products were found, so a
        // partial facet list could otherwise be served to every visitor until it expires.
        if (!is_array($response) || isset($response['errors'])) {
            return;
        }

        // When Nosto assigns or changes an A/B variation, the facets belong to that variation.
        // Serving them to a shopper who gets another variation could drop their selected filters.
        // Tests the request has but the response lacks (for example ended ones) are fine: the
        // request's tests are part of the key, so only shoppers with the same cookie share it.
        $responseAssignments = $this->abAssignments($response['data']['search']['abTests'] ?? []);
        $requestAssignments = $this->abAssignments($requestAbTests ?? []);
        if ($responseAssignments === null
            || $requestAssignments === null
            || array_diff($responseAssignments, $requestAssignments) !== []
        ) {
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
