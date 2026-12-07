<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupDestination;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;

interface BackupDestinationFilesystemAdapterFactoryInterface
{
    /**
     * Returns a new adapter at each call, so a long-running process never reuses a stale connection.
     *
     * @throws UnableToLoadPrivateKey when the private key file of an SFTP destination cannot be read
     */
    public function createFilesystemAdapter(BackupDestination $backupDestination): FilesystemAdapter;
}
