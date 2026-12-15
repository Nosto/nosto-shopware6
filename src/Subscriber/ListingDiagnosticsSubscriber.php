<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Subscriber;

use DateTimeImmutable;
use DateTimeZone;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class ListingDiagnosticsSubscriber implements EventSubscriberInterface
{
    private const TIMING_HEADERS = [
        'facet' => 'X-Nosto-Facet-Time',
        'search' => 'X-Nosto-Search-Time',
        'cm' => 'X-Nosto-Category-Time',
        'hydration' => 'X-Nosto-Shopware-Product-Load-Time',
        'analytics' => 'X-Nosto-Analytics-Time',
        'session-params' => 'X-Nosto-Session-Params-Time',
    ];

    private const COUNT_HEADERS = [
        'hit_count' => 'X-Nosto-Hits-Returned',
        'hits_with_product_id' => 'X-Nosto-Hits-With-Product-Id',
        'shopware_products_loaded' => 'X-Nosto-Shopware-Products-Loaded',
    ];

    /**
     * @return array<string, array{string, int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', -1024],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $attributes = $request->attributes;
        if (!ListingDiagnostics::hasMeasurements($request)) {
            return;
        }

        $context = $attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
        if (!$context instanceof SalesChannelContext) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $startedAt = $request->server->get('REQUEST_TIME_FLOAT');
        $measuredAt = microtime(true);
        $serverTime = is_numeric($startedAt) && $startedAt > 0 && $startedAt <= $measuredAt
            ? ($measuredAt - (float) $startedAt) * 1000
            : null;
        $timings = ListingDiagnostics::requestTimings($request);
        foreach (self::TIMING_HEADERS as $stage => $header) {
            if (isset($timings[$stage])) {
                $headers->set($header, sprintf('%.2Fms', $timings[$stage]));
            }
        }

        $counts = $attributes->get(ListingDiagnostics::PRODUCT_COUNTS, []);
        foreach (self::COUNT_HEADERS as $key => $header) {
            if (isset($counts[$key])) {
                $headers->set($header, (string) $counts[$key]);
            }
        }

        $listingSource = $attributes->get(ListingDiagnostics::LISTING_SOURCE);
        if ($listingSource !== null) {
            $headers->set('X-Nosto-Listing-Source', $listingSource);
        }
        $listingOutcome = $attributes->get(ListingDiagnostics::LISTING_OUTCOME);
        if ($listingOutcome !== null) {
            $headers->set('X-Nosto-Listing-Outcome', $listingOutcome);
        }
        $facetSource = $attributes->get(ListingDiagnostics::FACET_SOURCE);
        if ($facetSource !== null) {
            $headers->set('X-Nosto-Facet-Source', $facetSource);
        }

        if ($serverTime !== null) {
            $headers->set('X-Nosto-Total-Time', sprintf('%.2Fms', $serverTime));
        }
        $headers->set(
            'X-Nosto-Measured-At',
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
        );
    }
}
