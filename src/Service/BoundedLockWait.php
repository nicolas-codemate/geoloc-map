<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupTimeLimits;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\SharedLockInterface;

final class BoundedLockWait
{
    /**
     * Returns false when another process still holds the lock after the wait. With a wait of 0, the lock is tried once.
     */
    public static function tryAcquire(SharedLockInterface $lock, ClockInterface $clock, int $maximumWaitInSeconds): bool
    {
        $giveUpAt = $clock->now()->modify(sprintf('+%d seconds', $maximumWaitInSeconds));

        while (!$lock->acquire(false)) {
            if ($clock->now() >= $giveUpAt) {
                return false;
            }

            $clock->sleep(BackupTimeLimits::LOCK_POLLING_INTERVAL_IN_SECONDS);
        }

        return true;
    }
}
