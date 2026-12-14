<?php

declare(strict_types=1);

namespace App\DependencyInjection\Compiler;

use App\EventListener\ExpiredCacheEntriesPruningListener;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class PruneableCachePoolsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $pruneableCachePoolReferences = [];

        foreach ($container->findTaggedServiceIds('cache.pool') as $cachePoolServiceId => $tags) {
            $cachePoolDefinition = $container->getDefinition($cachePoolServiceId);
            if ($cachePoolDefinition->isAbstract()) {
                continue;
            }

            $isPruneable = $tags[0]['pruneable']
                ?? $container->getReflectionClass($cachePoolDefinition->getClass(), false)?->implementsInterface(PruneableInterface::class)
                ?? false;
            if (!$isPruneable) {
                continue;
            }

            $pruneableCachePoolReferences[$tags[0]['name'] ?? $cachePoolServiceId] = new Reference($cachePoolServiceId);
        }

        $container
            ->getDefinition(ExpiredCacheEntriesPruningListener::class)
            ->setArgument('$pruneableCachePools', new IteratorArgument($pruneableCachePoolReferences));
    }
}
