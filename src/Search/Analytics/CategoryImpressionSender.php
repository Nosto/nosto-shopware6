<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Search\Analytics;

use Exception;
use Nosto\Model\Analytics\AnalyticsCategoryMetadata;
use Nosto\NostoIntegration\Enums\ProductIdentifierOptions;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Utils\SearchHelper;
use Nosto\Operation\Category\AnalyticsCategoryTrackingGraphql;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

class CategoryImpressionSender
{
    public function __construct(
        private readonly ConfigProvider $configProvider,
        private readonly LoggerInterface $logger,
        private readonly Account\Provider $accountProvider,
        private readonly DeferredAnalyticsDispatcher $deferredAnalyticsDispatcher,
    ) {
    }

    /**
     * @param list<ProductEntity> $products the products the shopper sees, in display order
     */
    public function send(
        SalesChannelContext $context,
        array $products,
        CategoryEntity $category,
        int $page,
        Request $request,
    ): void {
        try {
            if (!ImpressionTrackingEligibility::allows($this->configProvider, $context, $request)) {
                return;
            }

            $merchantId = $this->configProvider->getAccountId(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            $appToken = $this->configProvider->getAppToken(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            if (!$appToken) {
                throw new Exception('No app token found for the current sales channel and language.');
            }
            $domain = null;
            if ($domains = $context->getSalesChannel()->getDomains()) {
                $domainId = (string) $this->configProvider->getDomainId(
                    $context->getSalesChannelId(),
                    $context->getLanguageId(),
                );

                $domain = $domains->has($domainId) ? $domains->get($domainId) : $domains->first();
            }
            $url = '';
            if ($category->getSeoUrls()->getElements() && $domain) {
                foreach ($category->getSeoUrls()->getElements() as $seoUrl) {
                    if ($seoUrl->getLanguageId() === $context->getLanguageId()
                        && $seoUrl->getSalesChannelId() === $context->getSalesChannelId()
                        && $seoUrl->getIsCanonical()
                    ) {
                        $url = rtrim($seoUrl->getSeoPathInfo(), '/');
                        break;
                    }
                }
            }
            $fullCategoryPath = '/' . $url;
            $productIdentifier = $this->configProvider->getProductIdentifier(
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            $productIds = array_map(
                fn (ProductEntity $product) => $productIdentifier === ProductIdentifierOptions::PRODUCT_NUMBER ? $product->getProductNumber() : $product->getId(),
                $products,
            );
            //php changes the . to _ in the cookie
            $sessionId = $request->cookies->get("2c_cId");
            if (!is_string($sessionId) || $sessionId === '') {
                return;
            }
            $userAgent = $request->headers->get('User-Agent');
            $account = $this->accountProvider->get(
                $context->getContext(),
                $context->getSalesChannelId(),
                $context->getLanguageId(),
            );
            if (!$account) {
                throw new Exception('No Nosto account found for the current sales channel and language.');
            }
            $tracker = $this->createTracker(
                $merchantId,
                $sessionId,
                $userAgent,
                $appToken,
                $account,
                $request->getHost(),
            );
            $metadata = new AnalyticsCategoryMetadata(
                //Either category or categoryId are needed
                $fullCategoryPath,
                $category->getId() ?? null,
            );

            $abTests = SearchHelper::getABTestsFromCookie($request);
            $this->deferredAnalyticsDispatcher->defer(
                $request,
                'Unable to send category impression analytics due to:',
                static fn () => $tracker->impression(
                    $metadata,
                    $productIds,
                    $page,
                    $abTests,
                ),
            );
        } catch (\Throwable $e) {
            //@ToDo maybe send the the error to the nosto
            //Just log the error and proceed
            $this->logger->error('Unable to send category impression analytics due to:' . $e->getMessage());
        }
    }

    /**
     * Separate, so tests can check what is sent without calling Nosto.
     */
    protected function createTracker(
        string $merchantId,
        string $sessionId,
        ?string $userAgent,
        string $appToken,
        Account $account,
        string $host,
    ): AnalyticsCategoryTrackingGraphql {
        return new AnalyticsCategoryTrackingGraphql(
            $merchantId,
            $sessionId,
            $userAgent,
            $appToken,
            $account->getNostoAccount(),
            $host,
        );
    }
}
