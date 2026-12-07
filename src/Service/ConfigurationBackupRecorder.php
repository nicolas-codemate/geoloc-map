<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Exception\UnreadableConfigurationBackupException;
use App\Exception\UnreadableConfigurationExportException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes one encrypted snapshot of the current configuration, unless it holds no map or the same configuration as the newest snapshot, then keeps the newest ones.
 */
final readonly class ConfigurationBackupRecorder
{
    public function __construct(
        private MapConfigurationExporter $mapConfigurationExporter,
        private ConfigurationBackupStore $configurationBackupStore,
        private ConfigurationBackupRetentionCount $configurationBackupRetentionCount,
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
            return $this->configurationBackupStore->runExclusively(
                fn (): ConfigurationBackupRecording => $this->recordWhileHoldingTheLock($reason, $retentionCount),
            );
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

        if ($reason->skipsSnapshotIdenticalToNewest()) {
            $identicalNewestBackup = $this->findNewestBackupHoldingTheSameConfiguration($plainConfigurationJson);

            if (null !== $identicalNewestBackup) {
                $this->logger->info(sprintf(
                    'Configuration backup "%s" not written: the configuration is identical to the newest backup "%s"',
                    $reason->value,
                    $identicalNewestBackup->id,
                ));

                return new ConfigurationBackupRecording(ConfigurationBackupRecordingStatus::IdenticalToNewest, $identicalNewestBackup);
            }
        }

        $createdBackup = $this->configurationBackupStore->write($plainConfigurationJson, $reason, $mapCount);
        $deletedBackups = $this->configurationBackupStore->deleteAllButNewest($retentionCount);

        $deletedBackupIds = array_map(static fn (ConfigurationBackup $deletedBackup): string => $deletedBackup->id, $deletedBackups);
        $this->logger->info(sprintf(
            'Configuration backup "%s" created, deleted by rotation: %s',
            $createdBackup->id,
            [] === $deletedBackupIds ? 'none' : implode(', ', $deletedBackupIds),
        ));

        return new ConfigurationBackupRecording(ConfigurationBackupRecordingStatus::Created, $createdBackup);
    }

    private function findNewestBackupHoldingTheSameConfiguration(string $plainConfigurationJson): ?ConfigurationBackup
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

        if ($newestBackupContents !== $plainConfigurationJson) {
            return null;
        }

        return $newestBackup;
    }
}
