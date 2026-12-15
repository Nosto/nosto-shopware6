<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Subscriber;

use Nosto\NostoIntegration\Search\Analytics\CategoryImpressionSender;
use Nosto\NostoIntegration\Subscriber\CategoryImpressionSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\Events\ProductListingResultEvent;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;

final class CategoryImpressionSubscriberTest extends TestCase
{
    /**
     * @var list<array{productIds: list<string>, category: ?string, page: int}>
     */
    private array $sent = [];

    public function testRunsAfterOtherResultSubscribers(): void
    {
        $subscriber = $this->createSubscriber();
        $listing = $this->createListing('category-a', ['p1', 'p2', 'p3']);
        $request = new Request();
        $subscriber->deferImpression($request, $listing, $this->createCategory('category-a'), 1);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $sentBeforeOtherListener = null;
        $dispatcher->addListener(
            ProductListingResultEvent::class,
            function (ProductListingResultEvent $event) use (&$sentBeforeOtherListener): void {
                $sentBeforeOtherListener = $this->sent !== [];
                $event->getResult()->remove('p2');
            },
        );
        $dispatcher->dispatch(new ProductListingResultEvent($request, $listing, $this->createContext()));

        self::assertFalse($sentBeforeOtherListener, 'the impression must be sent after the other listeners');
        self::assertSame([[
            'productIds' => ['p1', 'p3'],
            'category' => 'category-a',
            'page' => 1,
        ]], $this->sent);
    }

    public function testSendsTheDeferredImpressionOnce(): void
    {
        $subscriber = $this->createSubscriber();
        $listing = $this->createListing('category-a', ['p1', 'p2']);
        $request = new Request();
        $subscriber->deferImpression($request, $listing, $this->createCategory('category-a'), 3);

        $event = new ProductListingResultEvent($request, $listing, $this->createContext());
        $this->dispatch($subscriber, $event);
        $this->dispatch($subscriber, $event);

        self::assertSame([[
            'productIds' => ['p1', 'p2'],
            'category' => 'category-a',
            'page' => 3,
        ]], $this->sent);
    }

    public function testReplacedResultSendsOnlyTheNostoProductsStillShown(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $subscriber->deferImpression(
            $request,
            $this->createListing('category-a', ['p1', 'p2', 'p3']),
            $this->createCategory('category-a'),
            2,
        );

        // Another decorator between the Nosto route and Shopware's outer route returned a new result object,
        // reordered and mixed with its own product x1.
        $this->dispatch($subscriber, new ProductListingResultEvent(
            $request,
            $this->createListing('category-a', ['p3', 'x1', 'p1']),
            $this->createContext(),
        ));

        self::assertSame([[
            'productIds' => ['p3', 'p1'],
            'category' => 'category-a',
            'page' => 2,
        ]], $this->sent);
    }

    public function testReplacedResultWithoutNostoProductsSendsNothing(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $subscriber->deferImpression(
            $request,
            $this->createListing('category-a', ['p1', 'p2']),
            $this->createCategory('category-a'),
            1,
        );

        $this->dispatch($subscriber, new ProductListingResultEvent(
            $request,
            $this->createListing('category-a', ['x1', 'x2']),
            $this->createContext(),
        ));

        self::assertSame([], $this->sent);
    }

    public function testMatchesNostoResultBeforeCategory(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $first = $this->createListing('category-a', ['p1']);
        $second = $this->createListing('category-a', ['p2']);
        $subscriber->deferImpression($request, $first, $this->createCategory('category-a'), 1);
        $subscriber->deferImpression($request, $second, $this->createCategory('category-a'), 2);

        $this->dispatch($subscriber, new ProductListingResultEvent($request, $second, $this->createContext()));
        $this->dispatch($subscriber, new ProductListingResultEvent($request, $first, $this->createContext()));

        self::assertSame([
            [
                'productIds' => ['p2'],
                'category' => 'category-a',
                'page' => 2,
            ],
            [
                'productIds' => ['p1'],
                'category' => 'category-a',
                'page' => 1,
            ],
        ], $this->sent);
    }

    public function testNothingIsSentWhenTheResultEventIsNotDispatched(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $listing = $this->createListing('category-a', ['p1']);
        $subscriber->deferImpression($request, $listing, $this->createCategory('category-a'), 1);

        // E.g. a listing processor threw after the Nosto route returned. The end of the request drops it.
        $subscriber->reset();
        $this->dispatch($subscriber, new ProductListingResultEvent($request, $listing, $this->createContext()));

        self::assertSame([], $this->sent);
    }

    public function testListingsNotHandledByNostoSendNoImpression(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $subscriber->deferImpression(
            $request,
            $this->createListing('category-a', ['p1']),
            $this->createCategory('category-a'),
            1,
        );

        // Another category on the same request, and the same category on another request.
        $this->dispatch($subscriber, new ProductListingResultEvent(
            $request,
            $this->createListing('category-b', ['p1']),
            $this->createContext(),
        ));
        $this->dispatch($subscriber, new ProductListingResultEvent(
            new Request(),
            $this->createListing('category-a', ['p1']),
            $this->createContext(),
        ));

        self::assertSame([], $this->sent);
    }

    public function testSubscriberRemovingAllNostoProductsSendsNothing(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $listing = $this->createListing('category-a', ['p1', 'p2']);
        $subscriber->deferImpression($request, $listing, $this->createCategory('category-a'), 1);

        $listing->remove('p1');
        $listing->remove('p2');
        $this->dispatch($subscriber, new ProductListingResultEvent($request, $listing, $this->createContext()));

        self::assertSame([], $this->sent);
    }

    public function testEndOfRequestDropsPendingImpressions(): void
    {
        self::assertSame(
            ['reset', 0],
            CategoryImpressionSubscriber::getSubscribedEvents()[KernelEvents::TERMINATE],
        );
    }

    public function testDiscardDropsTheStaleImpressionOfTheCategoryOnly(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        // Nosto handled both, but their result events were never dispatched.
        $subscriber->deferImpression(
            $request,
            $this->createListing('category-a', ['p1']),
            $this->createCategory('category-a'),
            1,
        );
        $categoryB = $this->createListing('category-b', ['p2']);
        $subscriber->deferImpression($request, $categoryB, $this->createCategory('category-b'), 1);

        // Category a is loaded again, and Shopware handles it with the same product.
        $subscriber->discardImpressions($request, 'category-a');
        $this->dispatch($subscriber, new ProductListingResultEvent(
            $request,
            $this->createListing('category-a', ['p1']),
            $this->createContext(),
        ));
        self::assertSame([], $this->sent);

        $this->dispatch(
            $subscriber,
            new ProductListingResultEvent($request, $categoryB, $this->createContext()),
        );
        self::assertSame([[
            'productIds' => ['p2'],
            'category' => 'category-b',
            'page' => 1,
        ]], $this->sent);
    }

    public function testElementsThatAreNoProductEntitiesAreSkipped(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $partial = new PartialEntity();
        $partial->setUniqueIdentifier('partial');
        $listing = new ProductListingResult(
            'product',
            2,
            new EntityCollection([$partial, $this->createProduct('p1')]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        );

        $subscriber->deferImpression($request, $listing, $this->createCategory('category-a'), 1);
        $this->dispatch($subscriber, new ProductListingResultEvent($request, $listing, $this->createContext()));

        self::assertSame([[
            'productIds' => ['p1'],
            'category' => 'category-a',
            'page' => 1,
        ]], $this->sent);
    }

    public function testNestedLoadOfTheSameCategoryKeepsTheImpressionOfThePage(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $category = $this->createCategory('category-a');
        $pageListing = $this->createListing('category-a', ['p1', 'p2']);
        $subscriber->deferImpression($request, $pageListing, $category, 1);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        // A listener that loads the same category again while the page's event is dispatched, here handled by
        // Shopware with an overlapping product. The Nosto route discards first, then the result event follows.
        $dispatcher->addListener(
            ProductListingResultEvent::class,
            function (ProductListingResultEvent $event) use ($subscriber, $dispatcher, $request): void {
                if ($event->getResult()->getCurrentFilter('navigationId') !== 'category-a'
                    || $event->getResult()->has('x1')
                ) {
                    return;
                }
                $subscriber->discardImpressions($request, 'category-a');
                $dispatcher->dispatch(new ProductListingResultEvent(
                    $request,
                    $this->createListing('category-a', ['x1', 'p1']),
                    $this->createContext(),
                ));
            },
        );

        $dispatcher->dispatch(new ProductListingResultEvent($request, $pageListing, $this->createContext()));

        self::assertSame([[
            'productIds' => ['p1', 'p2'],
            'category' => 'category-a',
            'page' => 1,
        ]], $this->sent);
    }

    public function testNestedNostoLoadSendsBothImpressions(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $category = $this->createCategory('category-a');
        $pageListing = $this->createListing('category-a', ['p1', 'p2']);
        $subscriber->deferImpression($request, $pageListing, $category, 1);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $nestedListing = $this->createListing('category-a', ['p3']);
        $dispatcher->addListener(
            ProductListingResultEvent::class,
            function (ProductListingResultEvent $event) use (
                $subscriber,
                $dispatcher,
                $request,
                $category,
                $pageListing,
                $nestedListing
            ): void {
                if ($event->getResult() !== $pageListing) {
                    return;
                }
                $subscriber->discardImpressions($request, 'category-a');
                $subscriber->deferImpression($request, $nestedListing, $category, 2);
                $dispatcher->dispatch(new ProductListingResultEvent($request, $nestedListing, $this->createContext()));
            },
        );

        $dispatcher->dispatch(new ProductListingResultEvent($request, $pageListing, $this->createContext()));

        self::assertSame([
            [
                'productIds' => ['p3'],
                'category' => 'category-a',
                'page' => 2,
            ],
            [
                'productIds' => ['p1', 'p2'],
                'category' => 'category-a',
                'page' => 1,
            ],
        ], $this->sent);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function interruptedDispatch(): iterable
    {
        yield 'a listener stops propagation' => [false];
        yield 'a listener throws' => [true];
    }

    #[DataProvider('interruptedDispatch')]
    public function testClaimedImpressionOfAnInterruptedEventIsNeverSentLater(bool $throw): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $pageListing = $this->createListing('category-a', ['p1', 'p2']);
        $subscriber->deferImpression($request, $pageListing, $this->createCategory('category-a'), 1);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $dispatcher->addListener(
            ProductListingResultEvent::class,
            static function (ProductListingResultEvent $event) use ($pageListing, $throw): void {
                if ($event->getResult() !== $pageListing) {
                    return;
                }
                if ($throw) {
                    throw new \RuntimeException('Listener failed');
                }
                $event->stopPropagation();
            },
        );

        try {
            $dispatcher->dispatch(new ProductListingResultEvent($request, $pageListing, $this->createContext()));
        } catch (\RuntimeException) {
            // The caller recovers, e.g. a CMS element that renders without the listing.
        }

        // Later on the same request: the category is loaded again, Shopware handles it with an overlapping product.
        // Mirrors the Nosto route's call at the start of each load; the assertion does not depend on it.
        $subscriber->discardImpressions($request, 'category-a');
        $dispatcher->dispatch(new ProductListingResultEvent(
            $request,
            $this->createListing('category-a', ['p1']),
            $this->createContext(),
        ));

        self::assertSame([], $this->sent);
    }

    public function testAnEventClaimsOnlyOneImpression(): void
    {
        $subscriber = $this->createSubscriber();
        $request = new Request();
        $category = $this->createCategory('category-a');
        $first = $this->createListing('category-a', ['p1']);
        $second = $this->createListing('category-a', ['p2']);
        $subscriber->deferImpression($request, $first, $category, 1);
        $subscriber->deferImpression($request, $second, $category, 2);

        // Claimed twice, e.g. when the event is dispatched again while it is dispatched.
        $firstEvent = new ProductListingResultEvent($request, $first, $this->createContext());
        $subscriber->claimImpression($firstEvent);
        $subscriber->claimImpression($firstEvent);
        $subscriber->onProductListingResult($firstEvent);

        // The other impression is still available for its own event.
        $this->dispatch($subscriber, new ProductListingResultEvent($request, $second, $this->createContext()));

        self::assertSame([
            [
                'productIds' => ['p1'],
                'category' => 'category-a',
                'page' => 1,
            ],
            [
                'productIds' => ['p2'],
                'category' => 'category-a',
                'page' => 2,
            ],
        ], $this->sent);
    }

    public function testListenersAreRegisteredFirstAndLast(): void
    {
        self::assertSame(
            [['claimImpression', PHP_INT_MAX], ['onProductListingResult', PHP_INT_MIN]],
            CategoryImpressionSubscriber::getSubscribedEvents()[ProductListingResultEvent::class],
        );
    }

    /**
     * Runs both listeners, as the event dispatcher does.
     */
    private function dispatch(CategoryImpressionSubscriber $subscriber, ProductListingResultEvent $event): void
    {
        $subscriber->claimImpression($event);
        $subscriber->onProductListingResult($event);
    }

    private function createSubscriber(): CategoryImpressionSubscriber
    {
        $sender = $this->createMock(CategoryImpressionSender::class);
        $sender->method('send')->willReturnCallback(
            function (
                SalesChannelContext $context,
                array $products,
                CategoryEntity $category,
                int $page,
            ): void {
                $this->sent[] = [
                    'productIds' => array_map(
                        static fn (ProductEntity $product): string => $product->getId(),
                        $products,
                    ),
                    'category' => $category->getId(),
                    'page' => $page,
                ];
            },
        );

        return new CategoryImpressionSubscriber($sender);
    }

    private function createCategory(string $id): CategoryEntity
    {
        $category = new CategoryEntity();
        $category->setId($id);

        return $category;
    }

    /**
     * @param list<string> $productIds
     */
    private function createListing(string $categoryId, array $productIds): ProductListingResult
    {
        $products = new ProductCollection();
        foreach ($productIds as $id) {
            $products->add($this->createProduct($id));
        }

        $listing = new ProductListingResult(
            'product',
            $products->count(),
            $products,
            null,
            new Criteria(),
            Context::createDefaultContext(),
        );
        $listing->addCurrentFilter('navigationId', $categoryId);

        return $listing;
    }

    private function createProduct(string $id): ProductEntity
    {
        $product = new ProductEntity();
        $product->setId($id);

        return $product;
    }

    private function createContext(): SalesChannelContext
    {
        return $this->createMock(SalesChannelContext::class);
    }
}
