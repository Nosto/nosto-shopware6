<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Subscriber;

use Nosto\NostoIntegration\Model\ConfigProvider;
use Nosto\NostoIntegration\Storefront\Theme\ThemeOverrideInspector;
use Nosto\NostoIntegration\Struct\NostoService;
use Shopware\Core\SalesChannelRequest;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Checks the theme of the current sales channel when a storefront page is rendered, so that themes that drop Nosto's
 * tagging are found as well as themes that drop the search and category parts.
 */
class ThemeOverrideSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ThemeOverrideInspector $inspector,
        private readonly ConfigProvider $configProvider,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            StorefrontRenderEvent::class => 'onStorefrontRender',
        ];
    }

    public function onStorefrontRender(StorefrontRenderEvent $event): void
    {
        $context = $event->getSalesChannelContext();

        if (!$this->isNostoUsed($event)) {
            return;
        }

        $this->inspector->warnAboutLostBlocks(
            $context->getSalesChannelId() . '_'
            . $event->getRequest()->attributes->get(SalesChannelRequest::ATTRIBUTE_THEME_ID, ''),
        );
    }

    private function isNostoUsed(StorefrontRenderEvent $event): bool
    {
        $context = $event->getSalesChannelContext();

        // Set when Nosto handles the search or category listing of the page
        $nostoService = $context->getContext()->getExtension('nostoService');
        if ($nostoService instanceof NostoService && $nostoService->getEnabled()) {
            return true;
        }

        // Tagging and recommendations
        return $this->configProvider->isAccountEnabled($context->getSalesChannelId(), $context->getLanguageId());
    }
}
