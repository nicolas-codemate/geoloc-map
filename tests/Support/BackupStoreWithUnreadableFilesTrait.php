<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\ConfigurationBackupStore;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * For test cases that use TemporarySqliteDatabaseTrait and a client that keeps its kernel between requests.
 */
trait BackupStoreWithUnreadableFilesTrait
{
    /**
     * Call it before anything uses the backup store: the container refuses to replace a service in use.
     */
    private function useBackupStoreWithUnreadableFiles(): FilesystemWithUnreadableFiles
    {
        $container = static::getContainer();
        $fileEncrypter = $container->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);
        $clock = $container->get(ClockInterface::class);
        $this->assertInstanceOf(ClockInterface::class, $clock);
        $geolocDataDirectory = new GeolocDataDirectory($this->getTemporarySqliteDirectory());

        $backupFilesystem = new FilesystemWithUnreadableFiles();
        $container->set(ConfigurationBackupStore::class, new ConfigurationBackupStore(
            $fileEncrypter,
            $backupFilesystem,
            new OwnerOnlyFileWriter(new Filesystem()),
            $clock,
            static fn (): GeolocDataDirectory => $geolocDataDirectory,
        ));

        return $backupFilesystem;
    }
}
