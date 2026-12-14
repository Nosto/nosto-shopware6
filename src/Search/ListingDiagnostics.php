<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Search;

use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Entity\Product\Builder;
use Nosto\Result\Graphql\Search\SearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

final class ListingDiagnostics
{
    public const LISTING_SOURCE = '_nostoListingSource';

    public const FACET_REQUEST = '_nostoFacetRequest';

    public const FACET_SOURCE = '_nostoFacetSource';

    public const PRODUCT_COUNTS = '_nostoListingProductCounts';

    private const ENABLED = '_nostoListingDiagnosticsEnabled';

    private const INTERVALS = '_nostoListingIntervals';

    public static function initialize(
        Request $request,
        ConfigProvider $configProvider,
        SalesChannelContext $context,
    ): void {
        if ($request->attributes->has(self::ENABLED)) {
            return;
        }

        try {
            $enabled = $configProvider->isEnabledListingDiagnosticsHeaders(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
        } catch (Throwable) {
            // Diagnostics must not interrupt the storefront if the setting cannot be read.
            $enabled = false;
        }

        $request->attributes->set(self::ENABLED, $enabled);
    }

    public static function isEnabled(Request $request): bool
    {
        return $request->attributes->getBoolean(self::ENABLED);
    }

    public static function recordSource(?Request $request, string $attribute, string $source): void
    {
        if ($request !== null && self::isEnabled($request)) {
            $request->attributes->set($attribute, $source);
        }
    }

    public static function hasMeasurements(Request $request): bool
    {
        return self::isEnabled($request)
            && ($request->attributes->has(self::INTERVALS)
                || $request->attributes->has(self::LISTING_SOURCE)
                || $request->attributes->has(self::FACET_SOURCE));
    }

    public static function recordInterval(Request $request, string $stage, int $start, int $end): void
    {
        if (!self::isEnabled($request)) {
            return;
        }

        $intervals = $request->attributes->get(self::INTERVALS, []);
        $intervals[$stage][] = [$start, $end];
        $request->attributes->set(self::INTERVALS, $intervals);
    }

    /**
     * @return array<string, float>
     */
    public static function requestTimings(Request $request, int $finishedAt, ?float $serverTimeMs): array
    {
        $intervals = $request->attributes->get(self::INTERVALS, []);
        $listing = $intervals['listing'] ?? [];
        $phases = [];

        if ($listing !== []) {
            if ($serverTimeMs !== null) {
                $requestStart = $finishedAt - (int) round($serverTimeMs * 1_000_000);
                $firstListing = min(array_column($listing, 0));
                if ($requestStart <= $firstListing) {
                    $phases['pre-listing'] = [[$requestStart, $firstListing]];
                }
            }

            $phases['listing'] = $listing;
        }

        if (!empty($intervals['twig'])) {
            $phases['post-twig'] = [[max(array_column($intervals['twig'], 1)), $finishedAt]];
        }

        // Measure the additional coverage of each phase so nested operations never count twice.
        $covered = [];
        $coveredNs = 0;
        $timings = [];
        // Attribute overlap to specific operations before the broader request phases.
        foreach (['facet', 'search', 'cm', 'hydration', 'twig', 'pre-listing', 'listing', 'post-twig'] as $stage) {
            $phaseIntervals = $phases[$stage] ?? $intervals[$stage] ?? [];
            if ($phaseIntervals === []) {
                continue;
            }
            $covered = array_merge($covered, $phaseIntervals);
            $totalNs = self::coveredNanoseconds($covered);
            if ($totalNs > $coveredNs || self::coveredNanoseconds($phaseIntervals) === 0) {
                $timings[$stage] = ($totalNs - $coveredNs) / 1_000_000.0;
            }
            $coveredNs = $totalNs;
        }

        if ($serverTimeMs !== null) {
            $timings['unmeasured'] = max(0.0, $serverTimeMs - $coveredNs / 1_000_000);
        }

        return $timings;
    }

    /**
     * @param list<array{int, int}> $intervals
     */
    private static function coveredNanoseconds(array $intervals): int
    {
        usort($intervals, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $covered = 0;
        $coveredUntil = 0;
        foreach ($intervals as [$start, $end]) {
            $covered += max(0, $end - max($start, $coveredUntil));
            $coveredUntil = max($coveredUntil, $end);
        }

        return $covered;
    }

    public static function recordProductHits(Request $request, SearchResult $response): void
    {
        if (!self::isEnabled($request)) {
            return;
        }

        $hits = $response->getProducts()?->getHits() ?? [];
        $hitsWithProductId = 0;
        foreach ($hits as $hit) {
            foreach ($hit->getCustomFields() ?? [] as $field) {
                if ($field->getKey() !== Builder::PRODUCT_ID_KEY) {
                    continue;
                }

                $id = $field->getValue();
                if (is_string($id) && $id !== '') {
                    ++$hitsWithProductId;
                    break;
                }
            }
        }

        $request->attributes->set(self::PRODUCT_COUNTS, [
            'hit_count' => count($hits),
            'hits_with_product_id' => $hitsWithProductId,
        ]);
    }

    public static function recordLoadedProducts(Request $request, int $count): void
    {
        if (!self::isEnabled($request)) {
            return;
        }

        $counts = $request->attributes->get(self::PRODUCT_COUNTS);
        if ($counts === null) {
            return;
        }

        $counts['shopware_products_loaded'] = $count;
        $request->attributes->set(self::PRODUCT_COUNTS, $counts);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function measure(Request $request, string $stage, callable $operation): mixed
    {
        if (!self::isEnabled($request)) {
            return $operation();
        }

        $start = hrtime(true);

        try {
            return $operation();
        } finally {
            self::recordInterval($request, $stage, $start, hrtime(true));
        }
    }
}
