<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\Subscriber;

use Doctrine\DBAL\Connection;
use Nosto\NostoIntegration\Search\Analytics\CategoryImpressionSender;
use Nosto\NostoIntegration\Struct\CategoryImpression;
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
use Shopware\Core\System\SalesChannel\Api\ResponseFields;
use Shopware\Core\System\SalesChannel\Api\StructEncoder;
use Shopware\Core\System\SalesChannel\Entity\DefinitionRegistryChain;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Normalizer\JsonSerializableNormalizer;
use Symfony\Component\Serializer\Serializer;

final class CategoryImpressionSubscriberTest extends TestCase
{
    /**
     * @var list<array{productIds: list<string>, category: ?string, page: int}>
     */
    private array $sent = [];

    public function testListenerHasLowestPriority(): void
    {
        self::assertSame(
            ['onProductListingResult', PHP_INT_MIN],
            CategoryImpressionSubscriber::getSubscribedEvents()[ProductListingResultEvent::class],
        );
    }

    public function testRunsAfterOtherResultSubscribers(): void
    {
        $listing = $this->createNostoListing('category-a', ['p1', 'p2', 'p3'], 1);

        $dispatcher = $this->createDispatcher();
        $sentBeforeOtherListener = null;
        $dispatcher->addListener(
            ProductListingResultEvent::class,
            function (ProductListingResultEvent $event) use (&$sentBeforeOtherListener): void {
                $sentBeforeOtherListener = $this->sent !== [];
                $event->getResult()->remove('p2');
            },
        );
        $dispatcher->dispatch($this->createEvent($listing));

        self::assertFalse($sentBeforeOtherListener, 'the impression must be sent after the other listeners');
        self::assertSame([$this->impression(['p1', 'p3'], 'category-a', 1)], $this->sent);
    }

    public function testSendsTheImpressionOnceAndRemovesTheExtension(): void
    {
        $subscriber = $this->createSubscriber();
        $listing = $this->createNostoListing('category-a', ['p1', 'p2'], 3);

        $event = $this->createEvent($listing);
        $subscriber->onProductListingResult($event);
        $subscriber->onProductListingResult($event);

        self::assertSame([$this->impression(['p1', 'p2'], 'category-a', 3)], $this->sent);
        self::assertFalse($listing->hasExtension(CategoryImpression::EXTENSION_NAME));
    }

    public function testListingWithoutImpressionSendsNothing(): void
    {
        // E.g. a listing Shopware handled, or a new result another decorator replaced Nosto's result with: those
        // products are not Nosto results.
        $this->createSubscriber()->onProductListingResult(
            $this->createEvent($this->createListing('category-a', ['p1'])),
        );

        self::assertSame([], $this->sent);
    }

    public function testResultCopiedFromNostosSendsOnlyTheNostoProductsStillShown(): void
    {
        $nostoListing = $this->createNostoListing('category-a', ['p1', 'p2', 'p3'], 2);

        // Another decorator between the Nosto route and Shopware's outer route returned a copy of Nosto's result,
        // reordered and mixed with its own product x1. createFrom() copies the extensions.
        $copy = ProductListingResult::createFrom($nostoListing);
        $copy->clear();
        foreach (['p3', 'x1', 'p1'] as $id) {
            $copy->add($this->createProduct($id));
        }
        $this->createSubscriber()->onProductListingResult($this->createEvent($copy));

        self::assertSame([$this->impression(['p3', 'p1'], 'category-a', 2)], $this->sent);
    }

    public function testSubscriberRemovingAllNostoProductsSendsNothing(): void
    {
        $listing = $this->createNostoListing('category-a', ['p1', 'p2'], 1);
        $listing->remove('p1');
        $listing->remove('p2');

        $this->createSubscriber()->onProductListingResult($this->createEvent($listing));

        self::assertSame([], $this->sent);
        self::assertFalse($listing->hasExtension(CategoryImpression::EXTENSION_NAME));
    }

    public function testElementsThatAreNoProductEntitiesAreSkipped(): void
    {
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
        $listing->addExtension(
            CategoryImpression::EXTENSION_NAME,
            CategoryImpression::fromListing($listing, $this->createCategory('category-a'), 1),
        );

        $this->createSubscriber()->onProductListingResult($this->createEvent($listing));

        self::assertSame([$this->impression(['p1'], 'category-a', 1)], $this->sent);
    }

    public function testNestedNostoLoadSendsBothImpressions(): void
    {
        $pageListing = $this->createNostoListing('category-a', ['p1', 'p2'], 1);
        $nestedListing = $this->createNostoListing('category-a', ['p3'], 2);

        // A listener loads the same category again while the page's event is dispatched, also handled by Nosto.
        $dispatcher = $this->createDispatcher();
        $dispatcher->addListener(
            ProductListingResultEvent::class,
            function (ProductListingResultEvent $event) use ($dispatcher, $pageListing, $nestedListing): void {
                if ($event->getResult() !== $pageListing) {
                    return;
                }
                $dispatcher->dispatch($this->createEvent($nestedListing));
            },
        );

        $dispatcher->dispatch($this->createEvent($pageListing));

        self::assertSame([
            $this->impression(['p3'], 'category-a', 2),
            $this->impression(['p1', 'p2'], 'category-a', 1),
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
    public function testInterruptedEventSendsNothing(bool $throw): void
    {
        $pageListing = $this->createNostoListing('category-a', ['p1', 'p2'], 1);

        $dispatcher = $this->createDispatcher();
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
            $dispatcher->dispatch($this->createEvent($pageListing));
        } catch (\RuntimeException) {
            // The caller recovers, e.g. a CMS element that renders without the listing.
        }

        self::assertSame([], $this->sent);
        // Left on the result: only its name and apiAlias reach a Store API response, see testStoreApiResponse().
        self::assertTrue($pageListing->hasExtension(CategoryImpression::EXTENSION_NAME));
    }

    /**
     * @return iterable<string, array{0: bool, 1: array<string, mixed>|null}>
     */
    public static function storeApiResponses(): iterable
    {
        yield 'after the result event' => [true, null];
        yield 'without the result event' => [
            false,
            [
                CategoryImpression::EXTENSION_NAME => [
                    'apiAlias' => 'nosto_nosto_integration_struct_category_impression',
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $expectedExtensions
     */
    #[DataProvider('storeApiResponses')]
    public function testStoreApiResponse(bool $dispatched, ?array $expectedExtensions): void
    {
        $listing = $this->createNostoListing('category-a', ['p1'], 1);
        if ($dispatched) {
            $this->createSubscriber()->onProductListingResult($this->createEvent($listing));
        }

        $registry = $this->createMock(DefinitionRegistryChain::class);
        $registry->method('has')->willReturn(false);
        $encoder = new StructEncoder(
            $registry,
            new Serializer([new JsonSerializableNormalizer()]),
            $this->createMock(Connection::class),
        );

        $response = $encoder->encode($listing, new ResponseFields(null));

        // Never the category, page or product ids.
        self::assertSame($expectedExtensions, $response['extensions'] ?? null);
    }

    private function createDispatcher(): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($this->createSubscriber());

        return $dispatcher;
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
                $this->sent[] = $this->impression(
                    array_map(static fn (ProductEntity $product): string => $product->getId(), $products),
                    $category->getId(),
                    $page,
                );
            },
        );

        return new CategoryImpressionSubscriber($sender);
    }

    private function createEvent(ProductListingResult $listing): ProductListingResultEvent
    {
        return new ProductListingResultEvent(new Request(), $listing, $this->createMock(SalesChannelContext::class));
    }

    /**
     * @param list<string> $productIds
     *
     * @return array{productIds: list<string>, category: ?string, page: int}
     */
    private function impression(array $productIds, ?string $categoryId, int $page): array
    {
        return [
            'productIds' => $productIds,
            'category' => $categoryId,
            'page' => $page,
        ];
    }

    private function createCategory(string $id): CategoryEntity
    {
        $category = new CategoryEntity();
        $category->setId($id);

        return $category;
    }

    /**
     * A result as the Nosto listing route returns it.
     *
     * @param list<string> $productIds
     */
    private function createNostoListing(string $categoryId, array $productIds, int $page): ProductListingResult
    {
        $listing = $this->createListing($categoryId, $productIds);
        $listing->addExtension(
            CategoryImpression::EXTENSION_NAME,
            CategoryImpression::fromListing($listing, $this->createCategory($categoryId), $page),
        );

        return $listing;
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
}
