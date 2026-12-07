<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\ConfigurationBackupStore;
use Symfony\Component\Process\Process;

trait DestinationSynchronizationLockHolderTrait
{
    /**
     * Holds the lock of ConfigurationBackupStore::runWhileSynchronizingDestinations() from another process, as another container would, until stopped.
     */
    private function startDestinationSynchronizationLockHolderProcess(string $backupsDirectory): Process
    {
        $lockHolderCode = <<<'PHP'
            require 'vendor/autoload.php';
            $lockFactory = new Symfony\Component\Lock\LockFactory(new Symfony\Component\Lock\Store\FlockStore($argv[1]));
            $lock = $lockFactory->createLock($argv[2]);
            $lock->acquire(true);
            echo "locked\n";
            sleep(60);
            PHP;

        $lockHolderProcess = new Process(
            ['php', '-r', $lockHolderCode, '--', $backupsDirectory, ConfigurationBackupStore::DESTINATION_SYNCHRONIZATION_LOCK_NAME],
            dirname(__DIR__, 2),
        );
        $lockHolderProcess->start();
        $lockHolderProcess->waitUntil(static fn (string $outputType, string $output): bool => str_contains($output, 'locked'));
        $this->assertTrue($lockHolderProcess->isRunning(), $lockHolderProcess->getErrorOutput());

        return $lockHolderProcess;
    }
}
