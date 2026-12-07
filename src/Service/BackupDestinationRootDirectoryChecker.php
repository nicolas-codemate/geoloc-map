<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\BackupDestinationCheckFailedException;
use App\Model\BackupDestination;
use App\Model\S3ConnectionSettings;
use App\Model\SftpConnectionSettings;
use League\Flysystem\Filesystem;

final readonly class BackupDestinationRootDirectoryChecker
{
    /**
     * @throws BackupDestinationCheckFailedException when the configured SFTP directory does not exist
     */
    public function checkRootDirectoryExists(BackupDestination $destination, Filesystem $filesystem): void
    {
        $connectionSettings = $destination->connectionSettings;

        // A bucket has no directory: a prefix without any file simply lists nothing.
        $rootDirectoryExists = match (true) {
            $connectionSettings instanceof SftpConnectionSettings => $filesystem->directoryExists(''),
            $connectionSettings instanceof S3ConnectionSettings => true,
        };

        if (!$rootDirectoryExists) {
            throw BackupDestinationCheckFailedException::rootDirectoryNotFound();
        }
    }
}
