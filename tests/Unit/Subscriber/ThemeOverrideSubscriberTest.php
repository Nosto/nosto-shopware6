<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Subscriber;

use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Storefront\Theme\ThemeOverrideInspector;
use Nosto\NostoIntegration\Struct\NostoService;
use Nosto\NostoIntegration\Subscriber\ThemeOverrideSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Symfony\Component\HttpFoundation\Request;

final class ThemeOverrideSubscriberTest extends TestCase
{
    #[DataProvider('provideNostoUsage')]
    public function testChecksTheThemeOfTheSalesChannelWhenNostoIsUsed(
        ?bool $listingEnabled,
        bool $accountEnabled,
        bool $checked,
    ): void {
        $inspector = $this->createMock(ThemeOverrideInspector::class);
        $inspector->expects($checked ? self::once() : self::never())
            ->method('warnAboutLostBlocks')
            ->with('channel-1_theme-1');
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->method('isAccountEnabled')->with('channel-1', 'language-1')->willReturn($accountEnabled);

        (new ThemeOverrideSubscriber($inspector, $configProvider))->onStorefrontRender(
            $this->createEvent($listingEnabled),
        );
    }

    /**
     * @return iterable<string, array{0: bool|null, 1: bool, 2: bool}>
     */
    public static function provideNostoUsage(): iterable
    {
        yield 'Nosto listing' => [true, false, true];
        yield 'Nosto account for tagging and recommendations' => [null, true, true];
        yield 'Shopware listing with a Nosto account' => [false, true, true];
        yield 'no Nosto' => [false, false, false];
        yield 'no listing and no Nosto account' => [null, false, false];
    }

    private function createEvent(?bool $listingEnabled): StorefrontRenderEvent
    {
        $context = Context::createDefaultContext();
        if ($listingEnabled !== null) {
            $nostoService = new NostoService();
            $listingEnabled ? $nostoService->enable() : $nostoService->disable();
            $context->addExtension('nostoService', $nostoService);
        }

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getContext')->willReturn($context);
        $salesChannelContext->method('getSalesChannelId')->willReturn('channel-1');
        $salesChannelContext->method('getLanguageId')->willReturn('language-1');

        $request = new Request();
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_THEME_ID, 'theme-1');

        return new StorefrontRenderEvent('page.html.twig', [], $request, $salesChannelContext);
    }
}
