<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;

/**
 * For KernelTestCase classes.
 */
trait InMemoryBackupDestinationsTrait
{
    private function getAdapterFactory(): InMemoryBackupDestinationFilesystemAdapterFactory
    {
        $adapterFactory = static::getContainer()->get(BackupDestinationFilesystemAdapterFactoryInterface::class);
        $this->assertInstanceOf(InMemoryBackupDestinationFilesystemAdapterFactory::class, $adapterFactory);

        return $adapterFactory;
    }
}
