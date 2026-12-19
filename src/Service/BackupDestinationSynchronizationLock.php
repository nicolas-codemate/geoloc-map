<?php

declare(strict_types=1);

namespace App\Service;

use Closure;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;

/**
 * Holds another lock than ConfigurationBackupStore::runExclusively(), so sending backups to the destinations never delays a save.
 */
final readonly class BackupDestinationSynchronizationLock
{
    public const string LOCK_NAME = 'backup-destination-sync';

    public function __construct(
        private ConfigurationBackupStore $configurationBackupStore,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Returns false without running the operation when another process still holds the lock after the wait.
     *
     * @param Closure(): void $operation
     *
     * @throws LockExceptionInterface|IOException
     */
    public function runWhileHeld(Closure $operation, int $maximumWaitInSeconds): bool
    {
        $lock = $this->configurationBackupStore->createLockInBackupsDirectory(self::LOCK_NAME);
        if (!BoundedLockWait::tryAcquire($lock, $this->clock, $maximumWaitInSeconds)) {
            return false;
        }

        try {
            $operation();
        } finally {
            $lock->release();
        }

        return true;
    }
}
