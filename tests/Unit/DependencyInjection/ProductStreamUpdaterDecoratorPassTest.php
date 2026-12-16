<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Tests\Unit\DependencyInjection;

use Nosto\NostoIntegration\Decorator\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater;
use Nosto\NostoIntegration\DependencyInjection\ProductStreamUpdaterDecoratorPass;
use Nosto\NostoIntegration\EventListener\ProductStreamIndexerEvent;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\AbstractProductStreamUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater as CoreProductStreamUpdater;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class ProductStreamUpdaterDecoratorPassTest extends TestCase
{
    public function testKeepsDecoratorWhenIndexerAcceptsAbstractUpdater(): void
    {
        $container = $this->container();

        (new ProductStreamUpdaterDecoratorPass(IndexerWithAbstractUpdater::class))->process($container);

        self::assertTrue($container->hasDefinition(ProductStreamUpdater::class));
        self::assertFalse($container->hasDefinition(ProductStreamIndexerEvent::class));
    }

    public function testRemovesDecoratorWhenIndexerRequiresCoreUpdater(): void
    {
        $container = $this->container();

        (new ProductStreamUpdaterDecoratorPass(IndexerWithCoreUpdater::class))->process($container);

        self::assertFalse($container->hasDefinition(ProductStreamUpdater::class));
        self::assertTrue($container->hasDefinition(ProductStreamIndexerEvent::class));
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition(ProductStreamUpdater::class, new Definition(ProductStreamUpdater::class));
        $container->setDefinition(ProductStreamIndexerEvent::class, new Definition(ProductStreamIndexerEvent::class));

        return $container;
    }
}

final class IndexerWithAbstractUpdater
{
    public function __construct(
        public readonly AbstractProductStreamUpdater $streamUpdater,
    ) {
    }
}

final class IndexerWithCoreUpdater
{
    public function __construct(
        public readonly CoreProductStreamUpdater $streamUpdater,
    ) {
    }
}
