<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Utils;

use Nosto\Model\Analytics\AbTestAttribution;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Struct\Config;
use Nosto\NostoIntegration\Struct\NostoService;
use Nosto\NostoIntegration\Struct\PageInformation;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

class SearchHelper
{
    public static function shouldHandleRequest(
        SalesChannelContext $context,
        ConfigProvider $configProvider,
        bool $isNavigationPage = false,
        Request $request = null,
    ): bool {
        /** @var NostoService $nostoService */
        $nostoService = $context->getContext()->getExtension('nostoService');
        if ($nostoService?->getEnabled()) {
            return $nostoService->getEnabled();
        }

        $nostoService = new NostoService();
        $context->getContext()->addExtension('nostoService', $nostoService);

        $channelId = $context->getSalesChannelId();
        $languageId = $context->getLanguageId();
        $searchApiToken = $configProvider->getSearchToken($channelId, $languageId);
        $accountId = $configProvider->getAccountId($channelId, $languageId);
        if (!$searchApiToken || trim($searchApiToken) === '' || !$accountId || trim($accountId) === '') {
            return $nostoService->disable();
        }

        $isPreviewEnabled = $request ? static::isPreviewEnabled($request) : false;

        if ($isPreviewEnabled) {
            if (!$context->getContext()->hasExtension('nostoConfig')) {
                $nostoConfig = new Config($configProvider->toArray($channelId, $languageId));
                $context->getContext()->addExtension('nostoConfig', $nostoConfig);
            }
            return $nostoService->enable();
        }

        // A disabled account turns off search and category merchandising too, also when the tokens are still set.
        // Preview above still works, so merchants can try Nosto before they turn the account on.
        if (!$configProvider->isAccountEnabled($channelId, $languageId)) {
            return $nostoService->disable();
        }

        if (
            (!$isNavigationPage && !$configProvider->isSearchEnabled($channelId, $languageId)) ||
            ($isNavigationPage && !$configProvider->isNavigationEnabled($channelId, $languageId))
        ) {
            return $nostoService->disable();
        }

        if (!$context->getContext()->hasExtension('nostoConfig')) {
            $nostoConfig = new Config($configProvider->toArray($channelId, $languageId));
            $context->getContext()->addExtension('nostoConfig', $nostoConfig);
        }

        if (!$context->getContext()->hasExtension('nostoPageInformation')) {
            $nostoPageInformation = new PageInformation(!$isNavigationPage, $isNavigationPage);
            $context->getContext()->addExtension('nostoPageInformation', $nostoPageInformation);
        }

        return $nostoService->enable();
    }

    public static function isSearchPage(Request $request): bool
    {
        return str_contains($request->getRequestUri(), '/search');
    }

    public static function isNavigationPage(Request $request): bool
    {
        return $request->attributes->has('navigationId');
    }

    public static function isNostoEnabled(SalesChannelContext $context): bool
    {
        /** @var NostoService $nostoService */
        $nostoService = $context->getContext()->getExtension('nostoService');

        return $nostoService && $nostoService->getEnabled();
    }

    public static function disableNostoWhenEnabled(SalesChannelContext $context): void
    {
        if (!static::isNostoEnabled($context)) {
            return;
        }

        if (!$context->getContext()->hasExtension('nostoService')) {
            return;
        }

        /** @var NostoService $nostoService */
        $nostoService = $context->getContext()->getExtension('nostoService');
        $nostoService->disable();
    }

    private static function isPreviewEnabled(Request $request): bool
    {
        // Check cookie first (automatically sent with every request)
        $cookieValue = $request->cookies->get('nosto_preview');
        if ($cookieValue !== null) {
            return $cookieValue === '1';
        }

        // Fallback to session
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            return $request->getSession()->get('nosto_preview_enabled', false);
        }

        return false;
    }

    /**
     * @return AbTestAttribution[]
     */
    public static function getABTestsFromCookie(Request $request): array
    {
        try {
            $value = $request->cookies->get('nosto_ab_tests');
            if (!is_string($value) || $value === '') {
                return [];
            }
            $cookieValue = json_decode($value, true);
            if (!is_array($cookieValue)) {
                return [];
            }
            $attributions = [];

            foreach ($cookieValue as $abTest) {
                // Visitors can change the cookie, so skip entries that do not have the expected shape
                $id = self::getAbTestId(is_array($abTest) ? ($abTest['id'] ?? null) : null);
                $variation = is_array($abTest) ? ($abTest['activeVariation'] ?? null) : null;
                $variationId = self::getAbTestId(is_array($variation) ? ($variation['id'] ?? null) : null);

                if ($id !== null && $variationId !== null) {
                    $attributions[] = new AbTestAttribution($id, $variationId);
                }
            }

            return $attributions;
        } catch (\Throwable) {
            return [];
        }
    }

    private static function getAbTestId(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
