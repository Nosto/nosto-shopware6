<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Model;

use Nosto\NostoIntegration\Enums\CategoryNamingOptions;
use Nosto\NostoIntegration\Enums\CrossSellingSyncOptions;
use Nosto\NostoIntegration\Enums\CustomerDataMode;
use Nosto\NostoIntegration\Enums\ProductIdentifierOptions;
use Nosto\NostoIntegration\Enums\RatingOptions;
use Nosto\NostoIntegration\Enums\StockFieldOptions;
use Nosto\NostoIntegration\Model\Config\NostoConfigService;

class ConfigProvider
{
    public function __construct(
        private readonly NostoConfigService $configService,
    ) {
    }

    public function isAccountEnabled($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::ACCOUNT_ENABLED, $channelId, $languageId);
    }

    public function getAccountId($channelId = null, $languageId = null): string
    {
        return $this->configService->getString(NostoConfigService::ACCOUNT_ID, $channelId, $languageId);
    }

    public function getAccountName($channelId = null, $languageId = null): string
    {
        return $this->configService->getString(NostoConfigService::ACCOUNT_NAME, $channelId, $languageId);
    }

    public function getProductToken($channelId = null, $languageId = null): string
    {
        return $this->configService->getString(NostoConfigService::PRODUCT_TOKEN, $channelId, $languageId);
    }

    public function getEmailToken($channelId = null, $languageId = null): string
    {
        return $this->configService->getString(NostoConfigService::EMAIL_TOKEN, $channelId, $languageId);
    }

    public function getAppToken($channelId = null, $languageId = null): string
    {
        return $this->configService->getString(NostoConfigService::GRAPHQL_TOKEN, $channelId, $languageId);
    }

    public function getSearchToken($channelId = null, $languageId = null): string
    {
        return $this->configService->getString(NostoConfigService::SEARCH_TOKEN, $channelId, $languageId);
    }

    public function isSearchEnabled($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::ENABLE_SEARCH, $channelId, $languageId);
    }

    public function isNavigationEnabled($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::ENABLE_NAVIGATION, $channelId, $languageId);
    }

    public function shouldInitializeNostoAfterInteraction($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::INITIALIZE_NOSTO_AFTER_INTERACTION,
            $channelId,
            $languageId,
        );
    }

    public function getDomainId($channelId = null, $languageId = null): ?string
    {
        $domainId = $this->configService->get(NostoConfigService::DOMAIN_ID, $channelId, $languageId);
        return is_string($domainId) ? $domainId : null;
    }

    public function getFallbackImageUrl($channelId = null, $languageId = null): ?string
    {
        $value = $this->configService->get(
            NostoConfigService::FALLBACK_PRODUCT_IMAGE_URL,
            $channelId,
            $languageId,
        );

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @return string[]
     */
    public function getSelectedCustomFields(?string $channelId = null, ?string $languageId = null): array
    {
        $value = $this->configService->get(NostoConfigService::SELECTED_CUSTOM_FIELDS, $channelId, $languageId);
        return is_array($value) ? $value : [];
    }

    public function getTagFieldKey(int $tagNumber, $channelId = null, $languageId = null): array
    {
        $config = $this->configService->get(
            NostoConfigService::TAG_FIELD_TEMPLATE . $tagNumber,
            $channelId,
            $languageId,
        );
        if (is_string($config) && !empty($config)) {
            return [$config];
        } elseif (is_array($config)) {
            return $config;
        }
        return [];
    }

    public function getGoogleCategory($channelId = null, $languageId = null): ?string
    {
        return $this->configService->getString(NostoConfigService::GOOGLE_CATEGORY, $channelId, $languageId);
    }

    public function getProductIdentifier($channelId = null, $languageId = null): ProductIdentifierOptions
    {
        $value = $this->configService->get(NostoConfigService::PRODUCT_IDENTIFIER_FIELD, $channelId, $languageId);

        if (!is_string($value) || $value === '') {
            return ProductIdentifierOptions::PRODUCT_ID;
        }

        return ProductIdentifierOptions::tryFrom($value) ?? ProductIdentifierOptions::PRODUCT_ID;
    }

    public function getRatingReviews($channelId = null, $languageId = null): RatingOptions
    {
        $value = $this->configService->get(NostoConfigService::RATING_REVIEWS, $channelId, $languageId);

        if (!is_string($value) || $value === '') {
            return RatingOptions::SHOPWARE_RATINGS;
        }

        return RatingOptions::tryFrom($value) ?? RatingOptions::SHOPWARE_RATINGS;
    }

    public function getStockField($channelId = null, $languageId = null): StockFieldOptions
    {
        $value = $this->configService->get(NostoConfigService::STOCK_FIELD, $channelId, $languageId);

        if (!is_string($value) || $value === '') {
            return StockFieldOptions::AVAILABLE_STOCK;
        }

        return StockFieldOptions::tryFrom($value) ?? StockFieldOptions::AVAILABLE_STOCK;
    }

    public function getCrossSellingSyncOption($channelId = null, $languageId = null): CrossSellingSyncOptions
    {
        $value = $this->configService->get(NostoConfigService::CROSS_SELLING_SYNC_FIELD, $channelId, $languageId);

        if (!is_string($value) || $value === '') {
            return CrossSellingSyncOptions::NO_SYNC;
        }

        return CrossSellingSyncOptions::tryFrom($value) ?? CrossSellingSyncOptions::NO_SYNC;
    }

    public function getCategoryNamingOption($channelId = null, $languageId = null): CategoryNamingOptions
    {
        $value = $this->configService->get(NostoConfigService::CATEGORY_NAMING_FIELD, $channelId, $languageId);

        if (!is_string($value) || $value === '') {
            return CategoryNamingOptions::NO_ID;
        }

        return CategoryNamingOptions::tryFrom($value) ?? CategoryNamingOptions::NO_ID;
    }

    public function getCategoryBlocklist($channelId = null, $languageId = null): array
    {
        $value = $this->configService->get(NostoConfigService::CATEGORY_BLOCKLIST, $channelId, $languageId);
        return is_array($value) ? $value : [];
    }

    public function isEnabledProductSyncExtraLogging(
        ?string $channelId = null,
        ?string $languageId = null,
    ): bool {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_PRODUCT_SYNC_EXTRA_LOGGING,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledMultiCurrency($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_MULTI_CURRENCY,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledVariations($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::ENABLE_VARIATIONS, $channelId, $languageId);
    }

    public function isEnabledProductProperties($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::ENABLE_PRODUCT_PROPERTIES, $channelId, $languageId);
    }

    public function isEnabledAlternateImages($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::ENABLE_ALTERNATE_IMAGES, $channelId, $languageId);
    }

    public function isEnabledInventoryLevels($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::ENABLE_INVENTORY_LEVELS, $channelId, $languageId);
    }

    public function getCustomerDataMode($channelId = null, $languageId = null): CustomerDataMode
    {
        return CustomerDataMode::fromConfigValue(
            $this->configService->get(NostoConfigService::ENABLE_CUSTOMER_DATA_TO_NOSTO, $channelId, $languageId),
        );
    }

    /**
     * Whether customer PII may be sent to Nosto from backend sync jobs.
     *
     * Backend jobs run without an HTTP request, so the marketing "nosto_track" cookie
     * cannot be evaluated. Only the explicit "always" mode sends PII from the backend;
     * "rely-on-cookie" and "never" both suppress it.
     */
    public function shouldSendCustomerDataFromBackend($channelId = null, $languageId = null): bool
    {
        return $this->getCustomerDataMode($channelId, $languageId)->shouldSendCustomerData(false);
    }

    public function isEnabledSyncInactiveProducts($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_SYNC_INACTIVE_PRODUCTS,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledProductPublishedDateTagging($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_PRODUCT_PUBLISHED_DATE_TAGGING,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledReloadRecommendationsAfterAdding($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_RELOAD_RECOMMENDATIONS_AFTER_ADDING,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledIgnoreCookieConsent($channelId = null, $languageId = null): bool
    {
        $value = $this->configService->get(
            NostoConfigService::ENABLE_IGNORE_COOKIE_CONSENT,
            $channelId,
            $languageId,
        );

        // Defaults to ON (Nosto treated as an essential cookie) when never configured, so that
        // upgrading merchants keep the previous "Nosto loads for all visitors" behaviour.
        // Merchants can opt into strict, consent-gated loading by turning this off.
        return $value === null ? true : (bool) $value;
    }

    public function isEnabledSyncFirstAvailableVariant($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_SYNC_FIRST_AVAILABLE_VARIANT,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledProductLabellingSync($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_PRODUCT_LABELLING_SYNC,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledStoreAbandonedCartData($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_STORE_ABANDONED_CART_DATA,
            $channelId,
            $languageId,
        );
    }

    public function isDailyProductSyncEnabled($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::DAILY_PRODUCT_SYNC_ENABLED, $channelId, $languageId);
    }

    public function getDailyProductSyncTime($channelId = null, $languageId = null): ?string
    {
        return $this->configService->get(NostoConfigService::DAILY_PRODUCT_SYNC_TIME, $channelId, $languageId);
    }

    public function isOldJobCleanupEnabled($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(NostoConfigService::OLD_JOB_CLEANUP_ENABLED, $channelId, $languageId);
    }

    public function getOldJobCleanupPeriod($channelId = null, $languageId = null): ?int
    {
        return $this->configService->getInt(NostoConfigService::OLD_JOB_CLEANUP_PERIOD, $channelId, $languageId);
    }

    public function isOldNostoDataCleanupEnabled($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::OLD_NOSTO_DATA_CLEANUP_ENABLED,
            $channelId,
            $languageId,
        );
    }

    public function getOldNostoDataCleanupPeriod($channelId = null, $languageId = null): ?int
    {
        return $this->configService->getInt(
            NostoConfigService::OLD_NOSTO_DATA_CLEANUP_PERIOD,
            $channelId,
            $languageId,
        );
    }

    public function isCacheEnabled(?string $channelId = null, ?string $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_CACHE,
            $channelId,
            $languageId,
        );
    }

    public function getCacheTtl(?string $channelId = null, ?string $languageId = null): ?int
    {
        return $this->configService->get(NostoConfigService::CACHE_TTL, $channelId, $languageId);
    }

    public function isEnabledRedirectToThePDP($channelId = null, $languageId = null): ?int
    {
        return $this->configService->getInt(
            NostoConfigService::REDIRECT_TO_THE_PDP,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledProductVisibility($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_PRODUCT_VISIBILITY,
            $channelId,
            $languageId,
        );
    }

    public function isEnabledFallbackMechanism($channelId = null, $languageId = null): bool
    {
        return $this->configService->getBool(
            NostoConfigService::ENABLE_FALLBACK_MECHANISM,
            $channelId,
            $languageId,
        );
    }

    public function toArray($channelId = null, $languageId = null): array
    {
        $config = $this->configService->getConfigWithInheritance($channelId, $languageId);

        // Normalise the customer-data setting to its mode string. Stored values may still be
        // legacy booleans (before the select migration ran) which would break the typed
        // Config struct property; CustomerDataMode::fromConfigValue maps them safely.
        $config[NostoConfigService::ENABLE_CUSTOMER_DATA_TO_NOSTO] = CustomerDataMode::fromConfigValue(
            $config[NostoConfigService::ENABLE_CUSTOMER_DATA_TO_NOSTO] ?? null,
        )->value;

        return $config;
    }

    public function getBatchSize()
    {
        return $this->configService->get(NostoConfigService::SYNC_BATCH_SIZE, null, null);
    }
}
