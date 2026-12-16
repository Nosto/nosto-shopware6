<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\DependencyInjection;

use Nosto\NostoIntegration\Decorator\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater;
use ReflectionClass;
use ReflectionNamedType;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater as CoreProductStreamUpdater;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Older Shopware 6.6 versions inject the concrete ProductStreamUpdater into ProductIndexer, so a
 * decorator would break the container. There the decorator is removed and dynamic product group rule
 * changes are not synced, as before.
 */
class ProductStreamUpdaterDecoratorPass implements CompilerPassInterface
{
    /**
     * @param class-string $indexerClass
     */
    public function __construct(
        private readonly string $indexerClass = ProductIndexer::class,
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        if (!$this->indexerRequiresCoreUpdater()) {
            return;
        }

        $container->removeDefinition(ProductStreamUpdater::class);
    }

    private function indexerRequiresCoreUpdater(): bool
    {
        $constructor = (new ReflectionClass($this->indexerClass))->getConstructor();
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && $type->getName() === CoreProductStreamUpdater::class) {
                return true;
            }
        }

        return false;
    }
}
