<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Subscriber;

use Nosto\NostoIntegration\Search\Analytics\CategoryImpressionSender;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\Events\ProductListingResultEvent;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends the category impression for a listing Nosto handled, with the Nosto products the shopper actually sees.
 *
 * The Nosto listing route registers the impression. It is sent from ProductListingResultEvent, which Shopware's
 * outer listing route dispatches after the Nosto route returned. The impression is claimed for the event by the first
 * listener and sent by the last one, so the other subscribers have changed the result by then.
 *
 * The impression contains the products that are both in Nosto's result and in the final result of the event:
 * - Products a subscriber removed are not included.
 * - When another decorator replaced Nosto's result with a new one for the same category, only the Nosto products
 *   still in it are included. Products from other sources are not Nosto results.
 * - When none of Nosto's products are left, nothing is sent.
 *
 * Nothing is sent when the event is not dispatched (e.g. the request failed after the Nosto route), as the shopper
 * did not see the listing. Pending impressions are dropped at the end of every request and when a long-running worker
 * resets its services.
 */
class CategoryImpressionSubscriber implements EventSubscriberInterface, ResetInterface
{
    /**
     * Only for the current request. "claimedBy" is the result event that claimed the impression, null while unclaimed.
     * It is only used to recognise that event: the event may already be over (e.g. a listener stopped it).
     *
     * @var array<int, array{request: Request, listing: ProductListingResult, productIds: list<string>, category: CategoryEntity, page: int, claimedBy: ?ProductListingResultEvent}>
     */
    private array $pendingImpressions = [];

    public function __construct(
        private readonly CategoryImpressionSender $impressionSender,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}|list<array{0: string, 1: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ProductListingResultEvent::class => [
                ['claimImpression', PHP_INT_MAX],
                ['onProductListingResult', PHP_INT_MIN],
            ],
            KernelEvents::TERMINATE => ['reset', 0],
        ];
    }

    /**
     * Called by the Nosto listing route. The impression is sent when Shopware dispatches the result event.
     */
    public function deferImpression(
        Request $request,
        ProductListingResult $productListing,
        CategoryEntity $category,
        int $page,
    ): void {
        $this->pendingImpressions[] = [
            'request' => $request,
            'listing' => $productListing,
            // Taken now: subscribers may change the listing before the event is handled.
            'productIds' => $this->getProductIds($productListing),
            'category' => $category,
            'page' => $page,
            'claimedBy' => null,
        ];
    }

    /**
     * Runs first: claims the impression for this event, so a listener that loads the same category again while the
     * event is dispatched can neither discard it nor have its own result event pick it up.
     */
    public function claimImpression(ProductListingResultEvent $event): void
    {
        if ($this->findClaimedImpression($event) !== null) {
            return;
        }

        $index = $this->findPendingImpression($event->getRequest(), $event->getResult());
        if ($index === null) {
            return;
        }

        $this->pendingImpressions[$index]['claimedBy'] = $event;
    }

    /**
     * Runs last: sends the impression this event claimed, with the products of the final result.
     */
    public function onProductListingResult(ProductListingResultEvent $event): void
    {
        $index = $this->findClaimedImpression($event);
        if ($index === null) {
            return;
        }

        $impression = $this->pendingImpressions[$index];
        unset($this->pendingImpressions[$index]);

        // In the order of the final result, which is the order the shopper sees.
        $nostoProductIds = array_flip($impression['productIds']);
        $shownNostoProducts = array_values(array_filter(
            $this->getProducts($event->getResult()),
            static fn (ProductEntity $product): bool => isset($nostoProductIds[$product->getId()]),
        ));
        if ($shownNostoProducts === []) {
            return;
        }

        $this->impressionSender->send(
            $event->getSalesChannelContext(),
            $shownNostoProducts,
            $impression['category'],
            $impression['page'],
            $event->getRequest(),
        );
    }

    /**
     * Called by the Nosto listing route whenever a listing for the category is loaded. Shopware dispatches the result
     * event within each load, so an unclaimed impression still pending for the same request and category missed its
     * event (e.g. the listing processors threw and the caller recovered). Without this, a later listing of that
     * category that Nosto did not handle could be matched by category and sent as a Nosto impression.
     *
     * Claimed impressions are kept: their event is being dispatched, and a listener of it loads the category again.
     * Not covered: anything that loads the same category with the same request after the Nosto route returned but
     * before the impression is claimed (e.g. a listing processor, or a listener registered before this one at the
     * highest priority). The page's impression is then not sent; a wrong impression is never sent.
     */
    public function discardImpressions(Request $request, string $categoryId): void
    {
        $this->pendingImpressions = array_filter(
            $this->pendingImpressions,
            static fn (array $impression): bool => $impression['claimedBy'] !== null
                || $impression['request'] !== $request
                || $impression['category']->getId() !== $categoryId,
        );
    }

    /**
     * Drops impressions whose result event was never dispatched. Runs at the end of every request, and when a
     * long-running worker resets its services.
     */
    public function reset(): void
    {
        $this->pendingImpressions = [];
    }

    /**
     * An unclaimed impression with Nosto's own result object first. Otherwise one for the same category on the same
     * request, which means another decorator replaced Nosto's result.
     */
    private function findPendingImpression(Request $request, ProductListingResult $result): ?int
    {
        foreach ($this->pendingImpressions as $index => $impression) {
            if ($impression['claimedBy'] === null
                && $impression['request'] === $request
                && $impression['listing'] === $result
            ) {
                return $index;
            }
        }

        $categoryId = $result->getCurrentFilter('navigationId');
        foreach ($this->pendingImpressions as $index => $impression) {
            if ($impression['claimedBy'] === null
                && $impression['request'] === $request
                && $impression['category']->getId() === $categoryId
            ) {
                return $index;
            }
        }

        return null;
    }

    private function findClaimedImpression(ProductListingResultEvent $event): ?int
    {
        foreach ($this->pendingImpressions as $index => $impression) {
            if ($impression['claimedBy'] === $event) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Only full product entities: the impression needs their id or product number. Other elements (e.g. partial
     * entities) are skipped instead of failing the listing.
     *
     * @return list<ProductEntity>
     */
    private function getProducts(ProductListingResult $productListing): array
    {
        return array_values(array_filter(
            $productListing->getElements(),
            static fn (mixed $product): bool => $product instanceof ProductEntity,
        ));
    }

    /**
     * @return list<string>
     */
    private function getProductIds(ProductListingResult $productListing): array
    {
        return array_map(
            static fn (ProductEntity $product): string => $product->getId(),
            $this->getProducts($productListing),
        );
    }
}
