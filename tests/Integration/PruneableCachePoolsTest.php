<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\EventListener\ExpiredCacheEntriesPruningListener;
use App\Tests\Support\TypedServiceTrait;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\PruneableInterface;

class PruneableCachePoolsTest extends KernelTestCase
{
    use TypedServiceTrait;

    public function testTheListenerPrunesEveryPruneablePoolOfTheApplication(): void
    {
        self::bootKernel();

        $listener = $this->getService(ExpiredCacheEntriesPruningListener::class);
        $pruneableCachePoolsProperty = new ReflectionProperty(ExpiredCacheEntriesPruningListener::class, 'pruneableCachePools');
        $pruneableCachePools = iterator_to_array($pruneableCachePoolsProperty->getValue($listener), false);

        $this->assertContains(static::getContainer()->get('cache.rate_limiter'), $pruneableCachePools);
        $this->assertContains(static::getContainer()->get('geolocated_objects'), $pruneableCachePools);
        $this->assertContains(static::getContainer()->get('cache.app'), $pruneableCachePools);
        foreach ($pruneableCachePools as $pruneableCachePool) {
            $this->assertInstanceOf(PruneableInterface::class, $pruneableCachePool);
        }
    }
}
