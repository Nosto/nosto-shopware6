<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Search\Analytics;

use Nosto\NostoIntegration\Enums\CustomerDataMode;
use Nosto\NostoIntegration\Enums\ProductIdentifierOptions;
use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Model\Nosto\Account;
use Nosto\NostoIntegration\Search\Analytics\CategoryImpressionSender;
use Nosto\NostoIntegration\Search\Analytics\DeferredAnalyticsDispatcher;
use Nosto\NostoIntegration\Search\ListingDiagnostics;
use Nosto\Operation\Category\AnalyticsCategoryTrackingGraphql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class CategoryImpressionSenderTest extends TestCase
{
    public function testMissingAccountDoesNotBreakCategoryPage(): void
    {
        // App token is inherited from the default config, but no account exists for this language.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('No Nosto account found'));

        $this->sendImpression('app-token', null, $logger);
    }

    public function testIncompleteTokensDoNotBreakCategoryPage(): void
    {
        // Real account provider: the language is enabled and has an app token, but the product and email tokens
        // are empty. Token validation fails, the provider logs and skips it, so no account exists for the language.
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isAccountEnabled')->willReturn(true);
        $configProvider->method('getAccountName')->willReturn('account-name');
        $configProvider->method('getAppToken')->willReturn(str_repeat('a', 64));
        $configProvider->method('getProductToken')->willReturn('');
        $configProvider->method('getEmailToken')->willReturn('');
        $configProvider->method('isEnabledMultiCurrency')->willReturn(false);

        $language = new LanguageEntity();
        $language->setId('language-id');
        $channel = new SalesChannelEntity();
        $channel->setId('sales-channel-id');
        $channel->setLanguages(new LanguageCollection([$language]));

        $channelRepo = $this->createMock(EntityRepository::class);
        $channelRepo->method('search')->willReturn(new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$channel]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        $accountProvider = new Account\Provider($configProvider, $channelRepo, $this->createMock(
            LoggerInterface::class,
        ));
        self::assertNull($accountProvider->get(Context::createDefaultContext(), 'sales-channel-id', 'language-id'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('No Nosto account found'));

        $this->sendImpression(
            str_repeat('a', 64),
            $accountProvider->get(Context::createDefaultContext(), 'sales-channel-id', 'language-id'),
            $logger,
        );
    }

    public function testMissingAppTokenDoesNotBreakCategoryPage(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('No app token found'));

        $this->sendImpression('', null, $logger);
    }

    /**
     * @return iterable<string, array{0: ProductIdentifierOptions, 1: list<string>}>
     */
    public static function productIdentifiers(): iterable
    {
        yield 'product id' => [ProductIdentifierOptions::PRODUCT_ID, ['p2', 'p1']];
        yield 'product number' => [ProductIdentifierOptions::PRODUCT_NUMBER, ['SW-p2', 'SW-p1']];
    }

    /**
     * @param list<string> $expectedIds
     */
    #[DataProvider('productIdentifiers')]
    public function testSendsTheProductsInTheGivenOrder(
        ProductIdentifierOptions $productIdentifier,
        array $expectedIds,
    ): void {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isEnabledListingDiagnosticsHeaders')->willReturn(true);
        $configProvider->method('getAccountId')->willReturn('account-id');
        $configProvider->method('getAppToken')->willReturn('app-token');
        $configProvider->method('getProductIdentifier')->willReturn($productIdentifier);
        $configProvider->method('getCustomerDataMode')->willReturn(CustomerDataMode::RELY_ON_COOKIE);

        $accountProvider = $this->createMock(Account\Provider::class);
        $accountProvider->method('get')->willReturn($this->createMock(Account::class));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        $tracker = $this->createMock(AnalyticsCategoryTrackingGraphql::class);
        $tracker->expects(self::once())
            ->method('impression')
            ->with(self::anything(), $expectedIds, 3, self::anything());

        $deferredAnalyticsDispatcher = new DeferredAnalyticsDispatcher($logger);
        $sender = new class(
            $configProvider,
            $logger,
            $accountProvider,
            $deferredAnalyticsDispatcher,
            $tracker,
        ) extends CategoryImpressionSender {
            public function __construct(
                ConfigProvider $configProvider,
                LoggerInterface $logger,
                Account\Provider $accountProvider,
                DeferredAnalyticsDispatcher $deferredAnalyticsDispatcher,
                private readonly AnalyticsCategoryTrackingGraphql $tracker,
            ) {
                parent::__construct($configProvider, $logger, $accountProvider, $deferredAnalyticsDispatcher);
            }

            protected function createTracker(
                string $merchantId,
                string $sessionId,
                ?string $userAgent,
                string $appToken,
                Account $account,
                string $host,
            ): AnalyticsCategoryTrackingGraphql {
                return $this->tracker;
            }
        };

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $context->method('getSalesChannelId')->willReturn('sales-channel-id');
        $context->method('getLanguageId')->willReturn('language-id');

        $request = Request::create('/category');
        $request->cookies->set('2c_cId', 'session-id');
        $request->cookies->set('nosto-integration-allowed', '1');
        $request->cookies->set('nosto-track', '1');
        ListingDiagnostics::initialize($request, $configProvider, $context);

        $category = new CategoryEntity();
        $category->setId('category-id');
        $category->setSeoUrls(new SeoUrlCollection());

        $sender->send($context, [$this->createProduct('p2'), $this->createProduct('p1')], $category, 3, $request);

        self::assertTrue($request->attributes->has('nostoDeferredAnalytics'));
        $deferredAnalyticsDispatcher->onTerminate(new TerminateEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            new Response(),
        ));
    }

    private function createProduct(string $id): ProductEntity
    {
        $product = new ProductEntity();
        $product->setId($id);
        $product->setProductNumber('SW-' . $id);

        return $product;
    }

    private function sendImpression(string $appToken, ?Account $account, LoggerInterface $logger): void
    {
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('getAccountId')->willReturn('account-id');
        $configProvider->method('getAppToken')->willReturn($appToken);
        $configProvider->method('getProductIdentifier')->willReturn(ProductIdentifierOptions::PRODUCT_ID);
        $configProvider->method('getCustomerDataMode')->willReturn(CustomerDataMode::RELY_ON_COOKIE);

        $accountProvider = $this->createMock(Account\Provider::class);
        $accountProvider->method('get')->willReturn($account);

        $sender = new CategoryImpressionSender(
            $configProvider,
            $logger,
            $accountProvider,
            new DeferredAnalyticsDispatcher($logger),
        );

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $context->method('getSalesChannelId')->willReturn('sales-channel-id');
        $context->method('getLanguageId')->willReturn('language-id');

        $request = Request::create('/category');
        $request->cookies->set('2c_cId', 'session-id');
        $request->cookies->set('nosto-integration-allowed', '1');
        $request->cookies->set('nosto-track', '1');

        $category = new CategoryEntity();
        $category->setSeoUrls(new SeoUrlCollection());

        $sender->send($context, [], $category, 1, $request);
    }
}
