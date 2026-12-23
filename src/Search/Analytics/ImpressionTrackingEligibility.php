<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Search\Analytics;

use Nosto\NostoIntegration\Decorator\Storefront\Framework\Cookie\NostoCookieProvider;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Keeps server-side impression tracking aligned with the storefront's consent and opt-out state.
 */
final class ImpressionTrackingEligibility
{
    public static function allows(
        ConfigProvider $configProvider,
        SalesChannelContext $context,
        Request $request,
    ): bool {
        $hasConsent = (bool) $request->cookies->get(NostoCookieProvider::NOSTO_COOKIE_KEY)
            || (bool) $request->cookies->get(NostoCookieProvider::LEGACY_TRACK_ALLOW_COOKIE_KEY);
        if (!$hasConsent || !$request->cookies->get('2c_cId')) {
            return false;
        }

        $doNotTrack = !$configProvider
            ->getCustomerDataMode($context->getSalesChannelId(), $context->getLanguageId())
            ->shouldSendCustomerData((bool) $request->cookies->get(NostoCookieProvider::NOSTO_TRACK_COOKIE_KEY));

        return !$doNotTrack;
    }
}
