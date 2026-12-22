<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Cache\CacheItemPoolInterface;

/**
 * For KernelTestCase classes.
 */
trait CachePoolClearingTrait
{
    protected function clearCachePool(string $poolServiceId): void
    {
        $cachePool = static::getContainer()->get($poolServiceId);
        $this->assertInstanceOf(CacheItemPoolInterface::class, $cachePool);
        $cachePool->clear();
    }
}
