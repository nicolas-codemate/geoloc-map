<?php

declare(strict_types=1);

namespace App\Service;

use Closure;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * A lock file in GEOLOC_DATA_DIR, shared by every container that mounts the data directory. Call it in database mode only.
 */
final readonly class DataDirectoryLock
{
    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private ClockInterface $clock,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     *
     * @throws LockExceptionInterface|IOException LockConflictedException when another process still holds the lock after the wait
     */
    public function runWhileHeldOrThrow(string $lockName, int $maximumWaitInSeconds, string $lockDescription, Closure $operation): mixed
    {
        $dataDirectoryPath = ($this->geolocDataDirectoryProvider)()->path;
        // FlockStore would create a missing data directory, readable by everyone.
        if (!is_dir($dataDirectoryPath)) {
            throw new IOException(sprintf('The data directory does not exist: the %s lock cannot be taken.', $lockDescription), path: $dataDirectoryPath);
        }

        $lock = (new LockFactory(new FlockStore($dataDirectoryPath)))->createLock($lockName);

        return BoundedLockWait::runWhileHeldOrThrow($lock, $this->clock, $maximumWaitInSeconds, $lockDescription, $operation);
    }
}
