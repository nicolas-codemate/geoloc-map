<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupTimeLimits;
use Closure;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\SharedLockInterface;

final class BoundedLockWait
{
    /**
     * Returns false without running the operation when another process still holds the lock after the wait.
     * With a wait of 0, the lock is tried once.
     *
     * @param Closure(): void $operation
     */
    public static function runWhileHeld(SharedLockInterface $lock, ClockInterface $clock, int $maximumWaitInSeconds, Closure $operation): bool
    {
        if (!self::tryAcquire($lock, $clock, $maximumWaitInSeconds)) {
            return false;
        }

        self::runThenRelease($lock, $operation);

        return true;
    }

    /**
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     *
     * @throws LockConflictedException when another process still holds the lock after the wait
     */
    public static function runWhileHeldOrThrow(SharedLockInterface $lock, ClockInterface $clock, int $maximumWaitInSeconds, string $lockDescription, Closure $operation): mixed
    {
        if (!self::tryAcquire($lock, $clock, $maximumWaitInSeconds)) {
            throw new LockConflictedException(sprintf('The %s lock is still held by another process after %d seconds.', $lockDescription, $maximumWaitInSeconds));
        }

        return self::runThenRelease($lock, $operation);
    }

    private static function tryAcquire(SharedLockInterface $lock, ClockInterface $clock, int $maximumWaitInSeconds): bool
    {
        // In the zone of the clock, adding seconds moves the wall clock time: when the clocks go back during the wait, it would last one hour longer.
        $giveUpAt = $clock->now()->setTimezone(new DateTimeZone('UTC'))->modify(sprintf('+%d seconds', $maximumWaitInSeconds));

        while (!$lock->acquire(false)) {
            if ($clock->now() >= $giveUpAt) {
                return false;
            }

            $clock->sleep(BackupTimeLimits::LOCK_POLLING_INTERVAL_IN_SECONDS);
        }

        return true;
    }

    /**
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     */
    private static function runThenRelease(SharedLockInterface $lock, Closure $operation): mixed
    {
        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }
}
