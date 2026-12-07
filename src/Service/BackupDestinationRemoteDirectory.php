<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\BackupDestinationCheckFailedException;
use App\Model\BackupDestination;
use App\Model\EmailConnectionSettings;
use App\Model\S3ConnectionSettings;
use App\Model\SftpConnectionSettings;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use LogicException;
use Throwable;

/**
 * The directory or prefix of one backup destination, where files are listed, written and deleted by name.
 * It connects at the first operation and keeps the connection, or the failure to open it: a later operation never connects a second time.
 */
final class BackupDestinationRemoteDirectory
{
    private ?Filesystem $openedFilesystem = null;

    private ?Throwable $openingFailure = null;

    public function __construct(
        public readonly BackupDestination $destination,
        private readonly BackupDestinationFilesystemAdapterFactoryInterface $backupDestinationFilesystemAdapterFactory,
    ) {
    }

    /**
     * Reads the sizes from the listing itself, never fileExists() nor fileSize(): on S3, these ask for one file, which needs s3:GetObject, outside the documented policy.
     *
     * @return array<string, ?int> listed size of each file, by file name
     *
     * @throws Throwable
     */
    public function listFileSizesByName(): array
    {
        $fileSizesByName = [];
        foreach ($this->open()->listContents('', false) as $storageAttributes) {
            if ($storageAttributes instanceof FileAttributes) {
                $fileSizesByName[basename($storageAttributes->path())] = $storageAttributes->fileSize();
            }
        }

        return $fileSizesByName;
    }

    /**
     * @throws Throwable
     */
    public function writeFile(string $fileName, string $contents): void
    {
        $this->open()->write($fileName, $contents);
    }

    /**
     * @throws Throwable
     */
    public function deleteFile(string $fileName): void
    {
        $this->open()->delete($fileName);
    }

    /**
     * A listing without size, which no supported storage gives, counts as the right size rather than sending the file at every run.
     *
     * @param array<string, ?int> $listedFileSizesByName
     */
    public static function isListedWithSize(array $listedFileSizesByName, string $fileName, int $expectedSizeInBytes): bool
    {
        if (!array_key_exists($fileName, $listedFileSizesByName)) {
            return false;
        }

        $listedSizeInBytes = $listedFileSizesByName[$fileName];

        return null === $listedSizeInBytes || $listedSizeInBytes === $expectedSizeInBytes;
    }

    /**
     * The SFTP adapter reports no error when the server refuses a delete, and lists nothing when the listing fails: one new listing tells both.
     *
     * @param array<string, int> $writtenFileSizesByName
     * @param list<string> $deletedFileNames
     *
     * @throws BackupDestinationCheckFailedException when a written file is not listed with its size, or a deleted file is still listed
     * @throws Throwable
     */
    public function confirmOperationsByListing(array $writtenFileSizesByName, array $deletedFileNames): void
    {
        $listedFileSizesByName = $this->listFileSizesByName();

        foreach ($writtenFileSizesByName as $writtenFileName => $writtenSizeInBytes) {
            // PHP turns a file name made of digits only into an integer key.
            if (!self::isListedWithSize($listedFileSizesByName, (string) $writtenFileName, $writtenSizeInBytes)) {
                throw BackupDestinationCheckFailedException::operationsNotConfirmedByListing();
            }
        }

        foreach ($deletedFileNames as $deletedFileName) {
            if (array_key_exists($deletedFileName, $listedFileSizesByName)) {
                throw BackupDestinationCheckFailedException::operationsNotConfirmedByListing();
            }
        }
    }

    /**
     * @throws Throwable the failure of the first call, at each later call
     */
    private function open(): Filesystem
    {
        if (null !== $this->openingFailure) {
            throw $this->openingFailure;
        }

        if (null !== $this->openedFilesystem) {
            return $this->openedFilesystem;
        }

        try {
            $filesystem = new Filesystem($this->backupDestinationFilesystemAdapterFactory->createFilesystemAdapter($this->destination));
            $this->assertRootDirectoryExists($filesystem);
        } catch (Throwable $openingFailure) {
            $this->openingFailure = $openingFailure;

            throw $openingFailure;
        }

        $this->openedFilesystem = $filesystem;

        return $filesystem;
    }

    /**
     * @throws BackupDestinationCheckFailedException when the configured SFTP directory does not exist
     */
    private function assertRootDirectoryExists(Filesystem $filesystem): void
    {
        $connectionSettings = $this->destination->connectionSettings;

        // A bucket has no directory: a prefix without any file simply lists nothing.
        $rootDirectoryExists = match (true) {
            $connectionSettings instanceof SftpConnectionSettings => $filesystem->directoryExists(''),
            $connectionSettings instanceof S3ConnectionSettings => true,
            $connectionSettings instanceof EmailConnectionSettings => throw new LogicException('An e-mail destination has no filesystem.'),
        };

        if (!$rootDirectoryExists) {
            throw BackupDestinationCheckFailedException::rootDirectoryNotFound();
        }
    }
}
