<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\EventListener\ExpiredCacheEntriesPruningListener;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\PruneableInterface;

class PruneableCachePoolsTest extends KernelTestCase
{
    public function testTheListenerPrunesEveryPruneablePoolOfTheApplication(): void
    {
        self::bootKernel();

        $listener = static::getContainer()->get(ExpiredCacheEntriesPruningListener::class);
        $this->assertInstanceOf(ExpiredCacheEntriesPruningListener::class, $listener);
        $pruneableCachePoolsProperty = new ReflectionProperty(ExpiredCacheEntriesPruningListener::class, 'pruneableCachePools');
        $pruneableCachePools = iterator_to_array($pruneableCachePoolsProperty->getValue($listener));

        $this->assertArrayHasKey('cache.rate_limiter', $pruneableCachePools);
        $this->assertArrayHasKey('geolocated_objects', $pruneableCachePools);
        $this->assertArrayHasKey('cache.app', $pruneableCachePools);
        foreach ($pruneableCachePools as $pruneableCachePool) {
            $this->assertInstanceOf(PruneableInterface::class, $pruneableCachePool);
        }
    }
}
