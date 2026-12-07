<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\BackupDestinationCheckFailedException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationTestResult;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes, lists and deletes a probe file on a destination: the operations of a send and of the remote rotation.
 */
#[WithMonologChannel('backup_destination')]
final readonly class BackupDestinationTester
{
    // Starts with a dot and never matches a snapshot name, so neither the remote rotation nor a restore ever sees it.
    private const string PROBE_FILE_NAME_PREFIX = '.geoloc-map-destination-test-';

    private const string PROBE_FILE_CONTENTS = "Test file written by geoloc-map. It is deleted at once: if it stays, the delete was refused and it can be removed by hand.\n";

    public function __construct(
        private BackupDestinationFilesystemAdapterFactoryInterface $backupDestinationFilesystemAdapterFactory,
        private BackupDestinationRootDirectoryChecker $backupDestinationRootDirectoryChecker,
        private BackupDestinationFailureClassifier $backupDestinationFailureClassifier,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: every failure, an unexpected one included, becomes a failed result.
     */
    public function test(BackupDestination $destination): BackupDestinationTestResult
    {
        try {
            $this->writeListAndDeleteAProbeFile($destination);
        } catch (Throwable $exception) {
            $failure = $this->backupDestinationFailureClassifier->classify($exception);
            $this->logger->info(sprintf(
                'Backup destination "%s" test: %s (%s)',
                $destination->describe(),
                $failure->value,
                $this->backupDestinationFailureClassifier->describeForLog($exception),
            ));

            return BackupDestinationTestResult::failed($failure);
        }

        $this->logger->info(sprintf('Backup destination "%s" test: success', $destination->describe()));

        return BackupDestinationTestResult::succeeded();
    }

    /**
     * @throws Throwable
     */
    private function writeListAndDeleteAProbeFile(BackupDestination $destination): void
    {
        // Inside the try of the caller: the factory throws when the private key file cannot be read.
        $filesystem = new Filesystem($this->backupDestinationFilesystemAdapterFactory->createFilesystemAdapter($destination));

        $this->backupDestinationRootDirectoryChecker->checkRootDirectoryExists($destination, $filesystem);

        $probeFileName = self::PROBE_FILE_NAME_PREFIX . bin2hex(random_bytes(16));
        $filesystem->write($probeFileName, self::PROBE_FILE_CONTENTS);

        if (!$this->isListedWithItsSize($filesystem, $probeFileName)) {
            $this->deleteProbeFileLeftBehind($filesystem, $probeFileName);

            throw BackupDestinationCheckFailedException::operationsNotConfirmedByListing();
        }

        $filesystem->delete($probeFileName);

        // The SFTP adapter reports no error when the server refuses a delete: only a new listing tells.
        if (null !== $this->findListedFile($filesystem, $probeFileName)) {
            throw BackupDestinationCheckFailedException::operationsNotConfirmedByListing();
        }
    }

    /**
     * A listing without size, which no supported storage gives, counts as the right size, as for a send.
     */
    private function isListedWithItsSize(Filesystem $filesystem, string $probeFileName): bool
    {
        $listedProbeFile = $this->findListedFile($filesystem, $probeFileName);
        if (null === $listedProbeFile) {
            return false;
        }

        $listedSizeInBytes = $listedProbeFile->fileSize();

        return null === $listedSizeInBytes || strlen(self::PROBE_FILE_CONTENTS) === $listedSizeInBytes;
    }

    /**
     * Reads the listing, never fileExists() nor fileSize(): on S3, these ask for one file, which needs s3:GetObject, outside the documented policy.
     */
    private function findListedFile(Filesystem $filesystem, string $fileName): ?FileAttributes
    {
        foreach ($filesystem->listContents('', false) as $storageAttributes) {
            if ($storageAttributes instanceof FileAttributes && $fileName === basename($storageAttributes->path())) {
                return $storageAttributes;
            }
        }

        return null;
    }

    /**
     * The test already failed: an error here would hide its cause.
     */
    private function deleteProbeFileLeftBehind(Filesystem $filesystem, string $probeFileName): void
    {
        try {
            $filesystem->delete($probeFileName);
        } catch (Throwable) {
        }
    }
}
