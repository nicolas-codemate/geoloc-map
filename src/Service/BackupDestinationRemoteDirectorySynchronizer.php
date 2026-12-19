<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationFailureScope;
use App\Exception\BackupDestinationTimeBudgetSpentException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationSynchronizationResult;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Throwable;

/**
 * Copies the backups of GEOLOC_DATA_DIR/backups byte for byte to an SFTP or S3 destination, and deletes there the backups beyond the retention.
 * Keeps no state between runs: it compares the local listing with the remote one.
 */
#[WithMonologChannel('backup_destination')]
final readonly class BackupDestinationRemoteDirectorySynchronizer implements BackupDestinationTypeSynchronizerInterface
{
    public function __construct(
        private ConfigurationBackupStore $configurationBackupStore,
        private BackupDestinationFilesystemAdapterFactoryInterface $backupDestinationFilesystemAdapterFactory,
        private BackupDestinationFailureClassifier $backupDestinationFailureClassifier,
        private BackupDestinationAttemptRecorder $backupDestinationAttemptRecorder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function synchronizeDuringPass(
        BackupDestination $destination,
        BackupDestinationSynchronizationRun $run,
        array $localBackupsById,
    ): BackupDestinationSynchronizationResult {
        $remoteDirectory = $run->findOrCreateRemoteDirectory($destination, $this->backupDestinationFilesystemAdapterFactory);
        $timeBudget = $run->timeBudget;
        $describedDestination = $destination->describe();
        $sentFileSizesByName = [];
        $deletedFileNames = [];
        $firstFailure = null;

        try {
            $timeBudget->assertLeftAt($this->clock->now());
            $remoteFileSizesByName = $remoteDirectory->listFileSizesByName();
            $remoteBackupIds = $this->listRemoteBackupIds($remoteFileSizesByName);
            $targetBackupIds = $this->computeTargetBackupIds($remoteBackupIds, array_keys($localBackupsById), $run->retentionCount);

            foreach ($targetBackupIds as $targetBackupId) {
                $localBackup = $localBackupsById[$targetBackupId] ?? null;
                $targetFileName = $this->configurationBackupStore->buildBackupFileName($targetBackupId);
                if (null === $localBackup || BackupDestinationRemoteDirectory::isListedWithSize($remoteFileSizesByName, $targetFileName, $localBackup->sizeInBytes)) {
                    continue;
                }

                $timeBudget->assertLeftAt($this->clock->now());

                try {
                    $encryptedContents = $this->configurationBackupStore->readEncryptedContentsUnlessDeleted($targetBackupId);
                    if (null !== $encryptedContents) {
                        $remoteDirectory->writeFile($targetFileName, $encryptedContents);
                        $sentFileSizesByName[$targetFileName] = strlen($encryptedContents);
                    }
                } catch (Throwable $exception) {
                    // One backup that cannot be read or written keeps neither the other ones from being sent nor the rotation from running.
                    match ($this->backupDestinationFailureClassifier->classify($exception)->scope()) {
                        BackupDestinationFailureScope::Backup => $firstFailure ??= $exception,
                        BackupDestinationFailureScope::Recipient,
                        BackupDestinationFailureScope::Destination => throw $exception,
                    };
                }
            }

            foreach ($remoteBackupIds as $remoteBackupId) {
                if (in_array($remoteBackupId, $targetBackupIds, true)) {
                    continue;
                }

                $timeBudget->assertLeftAt($this->clock->now());
                $deletedFileName = $this->configurationBackupStore->buildBackupFileName($remoteBackupId);
                $remoteDirectory->deleteFile($deletedFileName);
                $deletedFileNames[] = $deletedFileName;
            }

            if ([] !== $sentFileSizesByName || [] !== $deletedFileNames) {
                $timeBudget->assertLeftAt($this->clock->now());
                $remoteDirectory->confirmOperationsByListing($sentFileSizesByName, $deletedFileNames);
            }
        } catch (BackupDestinationTimeBudgetSpentException $exception) {
            $this->backupDestinationAttemptRecorder->logTimeBudgetSpent($describedDestination, $exception->timeBudget);

            if (null === $firstFailure) {
                return $this->backupDestinationAttemptRecorder->recordStoppedByTimeBudget($describedDestination, $run->statusesOfRun, count($sentFileSizesByName), count($deletedFileNames));
            }
        } catch (Throwable $exception) {
            $firstFailure ??= $exception;
        }

        if (null !== $firstFailure) {
            return $this->backupDestinationAttemptRecorder->recordFailure($describedDestination, $run->statusesOfRun, $firstFailure, count($sentFileSizesByName), count($deletedFileNames));
        }

        $this->logger->info(sprintf(
            'Backup destination "%s": %d backups sent, %d deleted by remote rotation',
            $describedDestination,
            count($sentFileSizesByName),
            count($deletedFileNames),
        ));

        return BackupDestinationSynchronizationResult::succeeded($describedDestination, count($sentFileSizesByName), count($deletedFileNames));
    }

    /**
     * @param array<string, ?int> $remoteFileSizesByName
     *
     * @return list<string> ids of the remote files named like a backup
     */
    private function listRemoteBackupIds(array $remoteFileSizesByName): array
    {
        $remoteBackupIds = [];
        foreach (array_keys($remoteFileSizesByName) as $remoteFileName) {
            // PHP turns a file name made of digits only into an integer key.
            $remoteBackupId = $this->configurationBackupStore->parseBackupFileName((string) $remoteFileName);
            if (null !== $remoteBackupId) {
                $remoteBackupIds[] = $remoteBackupId;
            }
        }

        return $remoteBackupIds;
    }

    /**
     * The newest backups among the local and the remote ones: after the loss of the data volume, the remote copies stay until newer backups replace them,
     * and a backup deleted by hand on the server is neither sent again nor deleted remotely before newer ones push it out.
     *
     * @param list<string> $remoteBackupIds
     * @param list<string> $localBackupIds
     *
     * @return list<string> newest first
     */
    private function computeTargetBackupIds(array $remoteBackupIds, array $localBackupIds, int $retentionCount): array
    {
        $knownBackupIds = array_values(array_unique([...$remoteBackupIds, ...$localBackupIds]));

        // The id starts with a fixed-width UTC timestamp, so the id order is the creation order.
        usort($knownBackupIds, static fn (string $firstBackupId, string $secondBackupId): int => strcmp($secondBackupId, $firstBackupId));

        return array_slice($knownBackupIds, 0, $retentionCount);
    }
}
