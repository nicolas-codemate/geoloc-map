<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\ConfigurationBackupStore;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use Symfony\Component\Clock\ClockInterface;

/**
 * For test cases that use TemporarySqliteDatabaseTrait and a client that keeps its kernel between requests.
 */
trait BackupStoreWithUnreadableFilesTrait
{
    use TypedServiceTrait;

    /**
     * Call it before anything uses the backup store: the container refuses to replace a service in use.
     */
    private function useBackupStoreWithUnreadableFiles(): FilesystemWithUnreadableFiles
    {
        $backupFilesystem = new FilesystemWithUnreadableFiles();
        static::getContainer()->set(ConfigurationBackupStore::class, ConfigurationBackupStoreBuilder::build(
            $this->getService(FileEncrypter::class),
            new GeolocDataDirectory($this->getTemporarySqliteDirectory()),
            $this->getService(ClockInterface::class),
            $backupFilesystem,
        ));

        return $backupFilesystem;
    }
}
