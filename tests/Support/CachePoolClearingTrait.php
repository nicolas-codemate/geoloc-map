<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Psr\Cache\CacheItemPoolInterface;

/**
 * For KernelTestCase classes.
 */
trait CachePoolClearingTrait
{
    use TypedServiceTrait;

    protected function clearCachePool(string $poolServiceId): void
    {
        $this->getService(CacheItemPoolInterface::class, $poolServiceId)->clear();
    }
}
