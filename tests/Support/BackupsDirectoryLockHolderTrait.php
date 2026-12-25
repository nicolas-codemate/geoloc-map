<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

trait BackupsDirectoryLockHolderTrait
{
    /**
     * Holds a lock of the backups directory (a ConfigurationBackupStore lock name) from another process, as another container would, until stopped.
     */
    private function startBackupsDirectoryLockHolderProcess(string $backupsDirectory, string $lockName): Process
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
            ['php', '-r', $lockHolderCode, '--', $backupsDirectory, $lockName],
            dirname(__DIR__, 2),
        );
        $lockHolderProcess->start();
        $lockHolderProcess->waitUntil(static fn (string $outputType, string $output): bool => str_contains($output, 'locked'));
        $this->assertTrue($lockHolderProcess->isRunning(), $lockHolderProcess->getErrorOutput());

        return $lockHolderProcess;
    }
}
