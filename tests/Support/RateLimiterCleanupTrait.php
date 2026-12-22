<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Attributes\After;

/**
 * For KernelTestCase classes whose tests log in, or send a request whose number is limited.
 */
trait RateLimiterCleanupTrait
{
    use CachePoolClearingTrait;

    /**
     * The positive priority runs it before tearDown(), which stops the kernel.
     */
    #[After(priority: 10)]
    protected function clearRateLimiterPool(): void
    {
        $this->clearCachePool('cache.rate_limiter');
    }
}
