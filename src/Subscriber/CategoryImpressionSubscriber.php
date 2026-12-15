<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Subscriber;

use Nosto\NostoIntegration\Search\Analytics\CategoryImpressionSender;
use Nosto\NostoIntegration\Struct\CategoryImpression;
use Shopware\Core\Content\Product\Events\ProductListingResultEvent;
use Shopware\Core\Content\Product\ProductEntity;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Sends the category impression for a listing Nosto handled, with the Nosto products the shopper actually sees.
 *
 * The Nosto listing route adds a CategoryImpression extension to its result. It is sent from ProductListingResultEvent,
 * which Shopware's outer listing route dispatches after the Nosto route returned. This listener has the lowest
 * priority, so the subscribers with a higher priority have changed the result by then.
 *
 * The impression contains the products that are both in Nosto's result and in the final result of the event:
 * - Products a subscriber removed are not included.
 * - When none of Nosto's products are left, nothing is sent.
 *
 * Nothing is sent when the event is not dispatched or does not reach this listener (e.g. the request failed after the
 * Nosto route, or a listener with a higher priority stopped the event or threw), or when another decorator replaced
 * Nosto's result with a new one without its extensions, as those products are not Nosto results.
 * A copy made with createFrom() keeps the extension, so it is sent for the copy.
 */
class CategoryImpressionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly CategoryImpressionSender $impressionSender,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ProductListingResultEvent::class => ['onProductListingResult', PHP_INT_MIN],
        ];
    }

    public function onProductListingResult(ProductListingResultEvent $event): void
    {
        $result = $event->getResult();
        $impression = $result->getExtension(CategoryImpression::EXTENSION_NAME);
        if (!$impression instanceof CategoryImpression) {
            return;
        }

        // Sent once per result, even if the event is dispatched again for it. A copy of the result made with
        // createFrom() has its own extensions, so this does not remove it there.
        $result->removeExtension(CategoryImpression::EXTENSION_NAME);

        // In the order of the final result, which is the order the shopper sees.
        $nostoProductIds = array_flip($impression->getProductIds());
        $shownNostoProducts = array_values(array_filter(
            CategoryImpression::getProducts($result),
            static fn (ProductEntity $product): bool => isset($nostoProductIds[$product->getId()]),
        ));
        if ($shownNostoProducts === []) {
            return;
        }

        $this->impressionSender->send(
            $event->getSalesChannelContext(),
            $shownNostoProducts,
            $impression->getCategory(),
            $impression->getPage(),
            $event->getRequest(),
        );
    }
}
