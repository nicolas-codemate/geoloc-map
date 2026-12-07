<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\BackupDestination;
use App\Model\S3ConnectionSettings;
use App\Model\SftpConnectionSettings;
use App\Service\BackupDestinationFilesystemAdapterFactory;
use App\Service\ConfiguredBackupDestinations;
use Closure;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use LogicException;
use Throwable;

/**
 * Builds destinations on the sftp and s3 test servers of compose.override.yaml, started by "make test-backup-destinations".
 * Without their DSN variables, as in "make test", the test is skipped.
 */
trait RealBackupDestinationTrait
{
    protected const string SFTP_PASSWORD_DSN_VARIABLE = 'GEOLOC_TEST_SFTP_DSN';
    protected const string SFTP_PRIVATE_KEY_DSN_VARIABLE = 'GEOLOC_TEST_SFTP_KEY_DSN';
    protected const string S3_DSN_VARIABLE = 'GEOLOC_TEST_S3_DSN';

    // Reserved for documentation (RFC 5737): nothing answers there, so a connection waits for the timeout.
    protected const string UNREACHABLE_HOST = '192.0.2.1';

    protected const string SFTP_READ_ONLY_DIRECTORY = '/read-only';
    protected const string SFTP_UNDELETABLE_FILE_NAME = 'undeletable.txt';

    private function readRealDestinationDsnOrSkip(string $environmentVariableName): string
    {
        $destinationDsn = getenv($environmentVariableName);
        if (false === $destinationDsn || '' === $destinationDsn) {
            $this->markTestSkipped(sprintf('%s is empty: run "make test-backup-destinations".', $environmentVariableName));
        }

        return $destinationDsn;
    }

    private function resolveRealDestination(string $destinationDsn): BackupDestination
    {
        $destinations = new ConfiguredBackupDestinations($destinationDsn, ConfiguredBackupEmailDestinationBuilder::buildInactive())->resolve();
        if (1 !== count($destinations)) {
            throw new LogicException('A real destination DSN must hold exactly one destination.');
        }

        return $destinations[0];
    }

    private function createRealFilesystem(BackupDestination $destination): Filesystem
    {
        $filesystemAdapter = new BackupDestinationFilesystemAdapterFactory()->createFilesystemAdapter($destination);

        return new Filesystem($filesystemAdapter);
    }

    /**
     * @param array<string, mixed> $replacedSettings constructor arguments of SftpConnectionSettings, by name
     */
    private function replaceSftpConnectionSettings(BackupDestination $destination, array $replacedSettings): BackupDestination
    {
        if (!$destination->connectionSettings instanceof SftpConnectionSettings) {
            throw new LogicException('The destination is not an SFTP destination.');
        }

        $connectionSettings = new SftpConnectionSettings(...[...get_object_vars($destination->connectionSettings), ...$replacedSettings]);

        return new BackupDestination($destination->position, $destination->type, $destination->displayedHost, $destination->displayedPath, $connectionSettings);
    }

    /**
     * @param array<string, mixed> $replacedSettings constructor arguments of S3ConnectionSettings, by name
     */
    private function replaceS3ConnectionSettings(BackupDestination $destination, array $replacedSettings): BackupDestination
    {
        if (!$destination->connectionSettings instanceof S3ConnectionSettings) {
            throw new LogicException('The destination is not an S3 destination.');
        }

        $connectionSettings = new S3ConnectionSettings(...[...get_object_vars($destination->connectionSettings), ...$replacedSettings]);

        return new BackupDestination($destination->position, $destination->type, $destination->displayedHost, $destination->displayedPath, $connectionSettings);
    }

    /**
     * @return array<string, ?int> size of each file of the root, by path
     */
    private function listFileSizesByPath(Filesystem $filesystem): array
    {
        $fileSizesByPath = [];
        foreach ($filesystem->listContents('', false) as $storageAttributes) {
            if ($storageAttributes instanceof FileAttributes) {
                $fileSizesByPath[$storageAttributes->path()] = $storageAttributes->fileSize();
            }
        }

        return $fileSizesByPath;
    }

    private function generateUniqueTestFileName(): string
    {
        return sprintf('geoloc-map-test-%s.txt', bin2hex(random_bytes(8)));
    }

    private function catchFailureOf(Closure $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $throwable) {
            return $throwable;
        }

        $this->fail('The operation was expected to fail.');
    }
}
