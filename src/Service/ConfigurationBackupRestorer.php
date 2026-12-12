<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationRestoreStatus;
use App\Exception\StaleConfigurationImportException;
use App\Repository\MapDefinitionRepository;
use App\Security\ThrowableLogDescriber;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Replaces the stored configuration with a snapshot or an uploaded file, after writing a snapshot of the configuration it replaces.
 * The caller reads the whole source into memory first. The rotation of the backups runs only after a successful replacement, so a failed restore deletes nothing.
 */
final readonly class ConfigurationBackupRestorer
{
    public function __construct(
        private MapConfigurationImporter $mapConfigurationImporter,
        private MapDefinitionRepository $mapDefinitionRepository,
        private ConfigurationBackupRecorder $configurationBackupRecorder,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A failed replacement gives StorageFailed, never an exception: the EntityManager is then closed, so the caller answers with a message only.
     *
     * @param bool        $allowRestoreWithoutBackupOfUnreadableConfiguration restores even when the current configuration holds an object that cannot be decrypted, which is then lost
     * @param string|null $expectedConfigurationFingerprint                   the fingerprint of the configuration the preview was built on; null when no preview was shown
     */
    public function restore(
        string $plainConfigurationJson,
        bool $allowRestoreWithoutBackupOfUnreadableConfiguration = false,
        ?string $expectedConfigurationFingerprint = null,
    ): ConfigurationRestoreOutcome {
        $importAnalysis = $this->mapConfigurationImporter->analyseFileContents($plainConfigurationJson);
        if ($importAnalysis->hasErrors()) {
            return new ConfigurationRestoreOutcome(ConfigurationRestoreStatus::RefusedByValidation, $importAnalysis);
        }

        // Taken before the snapshot of the current configuration, so a change saved in between makes the replacement fail.
        $currentConfigurationFingerprint = $this->mapDefinitionRepository->computeConfigurationFingerprint();
        if (null !== $expectedConfigurationFingerprint && $expectedConfigurationFingerprint !== $currentConfigurationFingerprint) {
            return new ConfigurationRestoreOutcome(ConfigurationRestoreStatus::ConfigurationChanged, $importAnalysis);
        }

        $beforeRestoreRecording = $this->configurationBackupRecorder->record(ConfigurationBackupReason::BeforeRestore);

        $refusalStatus = match ($beforeRestoreRecording->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            ConfigurationBackupRecordingStatus::EmptyConfiguration => null,
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => $allowRestoreWithoutBackupOfUnreadableConfiguration
                ? null
                : ConfigurationRestoreStatus::RefusedUnreadableCurrentConfiguration,
            ConfigurationBackupRecordingStatus::Failed => ConfigurationRestoreStatus::BeforeRestoreBackupFailed,
        };

        if (null !== $refusalStatus) {
            return new ConfigurationRestoreOutcome($refusalStatus, $importAnalysis, $beforeRestoreRecording);
        }

        // replaceConfiguration() rethrows whatever fails inside its transaction, a listener's exception included.
        try {
            $this->mapConfigurationImporter->replaceConfiguration($importAnalysis, $expectedConfigurationFingerprint ?? $currentConfigurationFingerprint);
        } catch (StaleConfigurationImportException) {
            return new ConfigurationRestoreOutcome(ConfigurationRestoreStatus::ConfigurationChanged, $importAnalysis, $beforeRestoreRecording);
        } catch (Throwable $exception) {
            $this->logger->error(sprintf('Configuration restore failed, nothing was replaced: %s', ThrowableLogDescriber::describe($exception)));

            return new ConfigurationRestoreOutcome(ConfigurationRestoreStatus::StorageFailed, $importAnalysis, $beforeRestoreRecording);
        }

        $afterRestoreRecording = $this->configurationBackupRecorder->record(ConfigurationBackupReason::Restore);

        return new ConfigurationRestoreOutcome(
            ConfigurationRestoreStatus::Restored,
            $importAnalysis,
            $beforeRestoreRecording,
            $afterRestoreRecording,
        );
    }
}
