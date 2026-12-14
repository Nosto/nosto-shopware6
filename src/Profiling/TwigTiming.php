<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Profiling;

use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Shopware\Core\Profiling\Integration\ProfilerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

final class TwigTiming implements ProfilerInterface
{
    private const TRACE = 'twig-rendering';

    private const ACTIVE_TRACE = '_nostoActiveTwigTrace';

    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @param array<string> $tags
     */
    public function start(string $title, string $category, array $tags): void
    {
        if ($title !== self::TRACE) {
            return;
        }

        $request = $this->requestStack->getMainRequest();
        if ($request === null || !ListingDiagnostics::hasMeasurements($request)) {
            return;
        }

        $trace = $request->attributes->get(self::ACTIVE_TRACE);
        if ($trace === null) {
            $trace = [
                'start' => hrtime(true),
                'depth' => 0,
            ];
        }

        ++$trace['depth'];
        $request->attributes->set(self::ACTIVE_TRACE, $trace);
    }

    public function stop(string $title): void
    {
        if ($title !== self::TRACE) {
            return;
        }

        $request = $this->requestStack->getMainRequest();
        $trace = $request?->attributes->get(self::ACTIVE_TRACE);
        if ($request === null || $trace === null) {
            return;
        }

        // A nested storefront render is already included in the outer render's time.
        if (--$trace['depth'] > 0) {
            $request->attributes->set(self::ACTIVE_TRACE, $trace);
            return;
        }

        $request->attributes->remove(self::ACTIVE_TRACE);
        ListingDiagnostics::recordInterval($request, 'twig', $trace['start'], hrtime(true));
    }
}
