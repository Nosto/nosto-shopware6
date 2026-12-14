<?php

declare(strict_types=1);

namespace Nosto\NostoIntegration\Profiling;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class TwigTimingCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $parameter = 'shopware.profiler.integrations';
        if (!$container->hasParameter($parameter)) {
            return;
        }

        // Shopware only runs profiler integrations that are listed in this parameter.
        $integrations = $container->getParameter($parameter);
        if (is_array($integrations) && !in_array(TwigTiming::class, $integrations, true)) {
            $integrations[] = TwigTiming::class;
            $container->setParameter($parameter, $integrations);
        }
    }
}
