<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Exception\UnreadableConfigurationBackupException;
use App\Exception\UnreadableConfigurationExportException;
use App\Model\Coordinates;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes one encrypted snapshot of the current configuration, unless it holds no map or the same configuration as the newest snapshot. Written or skipped as identical, it then deletes the snapshots beyond the retention, except after the "before restore" reason: the restore rotates once it has replaced the configuration.
 */
final readonly class ConfigurationBackupRecorder
{
    public function __construct(
        private MapConfigurationExporter $mapConfigurationExporter,
        private ConfigurationBackupStore $configurationBackupStore,
        private ConfigurationBackupRetentionCount $configurationBackupRetentionCount,
        private BackupDestinationSynchronizationRequest $backupDestinationSynchronizationRequest,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: it runs once a save is committed, and a failed snapshot must not turn that save into an error page.
     */
    public function record(ConfigurationBackupReason $reason): ConfigurationBackupRecording
    {
        try {
            $retentionCount = $this->configurationBackupRetentionCount->resolve();

            // The export runs under the lock too, so the newest snapshot is the configuration seen by the last recording.
            $recording = $this->configurationBackupStore->runExclusively(
                fn (): ConfigurationBackupRecording => $this->recordWhileHoldingTheLock($reason, $retentionCount),
            );

            // An identical snapshot is sent too: the destinations may have missed it at the save that wrote it.
            match ($recording->status) {
                ConfigurationBackupRecordingStatus::Created,
                ConfigurationBackupRecordingStatus::IdenticalToNewest => $this->backupDestinationSynchronizationRequest->markAsRequested(),
                ConfigurationBackupRecordingStatus::EmptyConfiguration,
                ConfigurationBackupRecordingStatus::UnreadableConfiguration,
                ConfigurationBackupRecordingStatus::Failed => null,
            };

            return $recording;
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Configuration backup "%s" failed, the configuration itself is saved: %s: %s',
                $reason->value,
                $exception::class,
                $exception->getMessage(),
            ));

            return new ConfigurationBackupRecording(ConfigurationBackupRecordingStatus::Failed);
        }
    }

    private function recordWhileHoldingTheLock(ConfigurationBackupReason $reason, int $retentionCount): ConfigurationBackupRecording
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

            return new ConfigurationBackupRecording(
                ConfigurationBackupRecordingStatus::UnreadableConfiguration,
                unreadableObjectLabels: $exception->unreadableObjectLabels,
            );
        }

        /** @var list<array<string, mixed>> $exportedMapConfigurations */
        $exportedMapConfigurations = json_decode($plainConfigurationJson, true, flags: JSON_THROW_ON_ERROR);
        $mapCount = count($exportedMapConfigurations);

        // The import refuses a file without any map, so such a snapshot could never be restored.
        if (0 === $mapCount) {
            $this->logger->info(sprintf('Configuration backup "%s" not written: the configuration holds no map', $reason->value));

            return new ConfigurationBackupRecording(ConfigurationBackupRecordingStatus::EmptyConfiguration);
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

            return new ConfigurationBackupRecording(ConfigurationBackupRecordingStatus::IdenticalToNewest, $identicalNewestBackup);
        }

        $createdBackup = $this->configurationBackupStore->write($plainConfigurationJson, $reason, $mapCount);
        $deletedBackupIdList = $this->deleteBackupsBeyondTheRetention($reason, $retentionCount);
        $this->logger->info(sprintf(
            'Configuration backup "%s" created, deleted by rotation: %s',
            $createdBackup->id,
            $deletedBackupIdList,
        ));

        return new ConfigurationBackupRecording(ConfigurationBackupRecordingStatus::Created, $createdBackup);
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
            || $this->decodeWithRoundedDefaultCoordinates($newestBackupContents) === $exportedMapConfigurations;

        return $holdsTheSameConfiguration ? $newestBackup : null;
    }

    /**
     * A snapshot written before the default coordinates were rounded to 7 decimals restores the same maps as the rounded base: it is not a change.
     */
    private function decodeWithRoundedDefaultCoordinates(string $backupContents): mixed
    {
        $decodedBackup = json_decode($backupContents, true);
        if (!is_array($decodedBackup)) {
            return $decodedBackup;
        }

        foreach ($decodedBackup as $mapIndex => $pivotMapConfiguration) {
            if (!is_array($pivotMapConfiguration)) {
                continue;
            }

            foreach (['default_latitude', 'default_longitude'] as $coordinateKey) {
                if (is_float($pivotMapConfiguration[$coordinateKey] ?? null)) {
                    $decodedBackup[$mapIndex][$coordinateKey] = Coordinates::roundDefaultCoordinate($pivotMapConfiguration[$coordinateKey]);
                }
            }
        }

        return $decodedBackup;
    }
}
