<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Exception\UnreadableConfigurationBackupException;
use App\Exception\UnreadableConfigurationExportException;
use App\Model\ConfigurationBackup;
use App\Model\ConfigurationBackupRecordingResult;
use App\Security\ThrowableLogDescriber;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes one encrypted backup of the current configuration, unless it holds no map or the same configuration as the newest backup. Written or skipped as identical, it then deletes the backups beyond the retention, except for the reasons recorded before an import, a deletion or a restore: the recording after the change rotates.
 */
#[WithMonologChannel('configuration_backup')]
final readonly class ConfigurationBackupRecorder
{
    public function __construct(
        private MapConfigurationExporter $mapConfigurationExporter,
        private ConfigurationBackupStore $configurationBackupStore,
        private MapConfigurationImporter $mapConfigurationImporter,
        private ConfigurationBackupRetentionCount $configurationBackupRetentionCount,
        private BackupDestinationSynchronizationRequest $backupDestinationSynchronizationRequest,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: it runs once a save is committed, or just before an import, a map deletion or a restore, and a failed backup must not turn that change into an error page.
     */
    public function record(ConfigurationBackupReason $reason): ConfigurationBackupRecordingResult
    {
        try {
            $retentionCount = $this->configurationBackupRetentionCount->resolve();

            // The export runs under the lock too, so the newest backup is the configuration seen by the last recording.
            $recordingResult = $this->configurationBackupStore->runExclusively(
                fn (): ConfigurationBackupRecordingResult => $this->recordWhileHoldingTheLock($reason, $retentionCount),
            );

            // An identical backup is sent too: the destinations may have missed it at the save that wrote it.
            match ($recordingResult->status) {
                ConfigurationBackupRecordingStatus::Created,
                ConfigurationBackupRecordingStatus::IdenticalToNewest => $this->backupDestinationSynchronizationRequest->markAsRequested(),
                ConfigurationBackupRecordingStatus::EmptyConfiguration,
                ConfigurationBackupRecordingStatus::UnreadableConfiguration,
                ConfigurationBackupRecordingStatus::Failed => null,
            };

            return $recordingResult;
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Configuration backup "%s" failed, %s: %s',
                $reason->value,
                $reason->describeConsequenceOfAFailedRecording(),
                ThrowableLogDescriber::describe($exception),
            ));

            return new ConfigurationBackupRecordingResult(ConfigurationBackupRecordingStatus::Failed);
        }
    }

    private function recordWhileHoldingTheLock(ConfigurationBackupReason $reason, int $retentionCount): ConfigurationBackupRecordingResult
    {
        try {
            $plainConfigurationJson = $this->mapConfigurationExporter->exportAsJson();
        } catch (UnreadableConfigurationExportException $exception) {
            $this->logger->error(sprintf(
                'Configuration backup "%s" not written: %d objects cannot be decrypted (%s)',
                $reason->value,
                count($exception->unreadableObjectLabels),
                implode(', ', $exception->unreadableObjectLabels),
            ));

            return new ConfigurationBackupRecordingResult(
                ConfigurationBackupRecordingStatus::UnreadableConfiguration,
                unreadableObjectLabels: $exception->unreadableObjectLabels,
            );
        }

        /** @var list<array<string, mixed>> $exportedMapConfigurations */
        $exportedMapConfigurations = json_decode($plainConfigurationJson, true, flags: JSON_THROW_ON_ERROR);
        $mapCount = count($exportedMapConfigurations);

        // The import refuses a file without any map, so such a backup could never be restored.
        if (0 === $mapCount) {
            $this->logger->info(sprintf('Configuration backup "%s" not written: the configuration holds no map', $reason->value));

            return new ConfigurationBackupRecordingResult(ConfigurationBackupRecordingStatus::EmptyConfiguration);
        }

        $identicalNewestBackup = $this->findNewestBackupHoldingTheSameConfiguration($plainConfigurationJson, $exportedMapConfigurations);

        if (null !== $identicalNewestBackup) {
            $deletedBackupIdList = $this->deleteBackupsBeyondTheRetention($reason, $retentionCount);
            $this->logger->info(sprintf(
                'Configuration backup "%s" not written: the configuration is identical to the newest backup "%s", deleted by rotation: %s',
                $reason->value,
                $identicalNewestBackup->id,
                $deletedBackupIdList,
            ));

            return new ConfigurationBackupRecordingResult(ConfigurationBackupRecordingStatus::IdenticalToNewest, $identicalNewestBackup);
        }

        $createdBackup = $this->configurationBackupStore->write($plainConfigurationJson, $reason, $mapCount);
        $deletedBackupIdList = $this->deleteBackupsBeyondTheRetention($reason, $retentionCount);
        $this->logger->info(sprintf(
            'Configuration backup "%s" created, deleted by rotation: %s',
            $createdBackup->id,
            $deletedBackupIdList,
        ));

        return new ConfigurationBackupRecordingResult(ConfigurationBackupRecordingStatus::Created, $createdBackup);
    }

    /**
     * @return string the deleted backup ids, comma-separated, or "none"
     */
    private function deleteBackupsBeyondTheRetention(ConfigurationBackupReason $reason, int $retentionCount): string
    {
        if (!$reason->deletesBackupsBeyondTheRetention()) {
            return 'none';
        }

        $deletedBackups = $this->configurationBackupStore->deleteAllButNewest($retentionCount);
        $deletedBackupIds = array_map(static fn (ConfigurationBackup $deletedBackup): string => $deletedBackup->id, $deletedBackups);

        return [] === $deletedBackupIds ? 'none' : implode(', ', $deletedBackupIds);
    }

    /**
     * @param list<array<string, mixed>> $exportedMapConfigurations the decoded $plainConfigurationJson
     */
    private function findNewestBackupHoldingTheSameConfiguration(string $plainConfigurationJson, array $exportedMapConfigurations): ?ConfigurationBackup
    {
        $newestBackup = $this->configurationBackupStore->list()[0] ?? null;
        if (null === $newestBackup) {
            return null;
        }

        try {
            $newestBackupContents = $this->configurationBackupStore->readDecryptedContents($newestBackup->id);
        } catch (UnreadableConfigurationBackupException $exception) {
            $this->logger->warning(sprintf('%s A new backup is written.', $exception->getMessage()));

            return null;
        }

        $holdsTheSameConfiguration = $newestBackupContents === $plainConfigurationJson
            || $this->holdsTheSameMapsAfterRestoreNormalisation($newestBackupContents, $exportedMapConfigurations);

        return $holdsTheSameConfiguration ? $newestBackup : null;
    }

    /**
     * A backup written by an older version restores the same maps as the base: it is not a change.
     *
     * @param list<array<string, mixed>> $exportedMapConfigurations
     */
    private function holdsTheSameMapsAfterRestoreNormalisation(string $backupContents, array $exportedMapConfigurations): bool
    {
        $analysisResult = $this->mapConfigurationImporter->analyseDecodedBackup(json_decode($backupContents, true));

        return !$analysisResult->hasErrors()
            && $this->mapConfigurationImporter->convertToStoredPivots($analysisResult) === $exportedMapConfigurations;
    }
}
