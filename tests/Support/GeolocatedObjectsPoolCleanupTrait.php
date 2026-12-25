<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Attributes\After;

/**
 * For KernelTestCase classes whose tests store positions or source statuses.
 */
trait GeolocatedObjectsPoolCleanupTrait
{
    use CachePoolClearingTrait;

    /**
     * The positive priority runs it before tearDown(), which stops the kernel.
     */
    #[After(priority: 10)]
    protected function clearGeolocatedObjectsPool(): void
    {
        $this->clearCachePool('geolocated_objects');
    }
}
