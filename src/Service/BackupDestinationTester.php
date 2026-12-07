<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\BackupDestinationCheckFailedException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationTestResult;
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
        $remoteDirectory = new BackupDestinationRemoteDirectory($destination, $this->backupDestinationFilesystemAdapterFactory);
        $probeFileName = self::PROBE_FILE_NAME_PREFIX . bin2hex(random_bytes(16));

        $remoteDirectory->writeFile($probeFileName, self::PROBE_FILE_CONTENTS);

        try {
            $remoteDirectory->confirmOperationsByListing([$probeFileName => strlen(self::PROBE_FILE_CONTENTS)], []);
        } catch (BackupDestinationCheckFailedException $exception) {
            $this->deleteProbeFileLeftBehind($remoteDirectory, $probeFileName);

            throw $exception;
        }

        $remoteDirectory->deleteFile($probeFileName);
        $remoteDirectory->confirmOperationsByListing([], [$probeFileName]);
    }

    /**
     * The test already failed: an error here would hide its cause.
     */
    private function deleteProbeFileLeftBehind(BackupDestinationRemoteDirectory $remoteDirectory, string $probeFileName): void
    {
        try {
            $remoteDirectory->deleteFile($probeFileName);
        } catch (Throwable) {
        }
    }
}
