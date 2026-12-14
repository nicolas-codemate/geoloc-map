<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementKind;
use App\Enum\ConfigurationReplacementStatus;
use App\Exception\StaleConfigurationImportException;
use App\Repository\MapDefinitionRepository;
use App\Security\ThrowableLogDescriber;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Replaces the stored configuration with a snapshot or an uploaded file, after writing a snapshot of the configuration it replaces.
 * The caller reads the whole source into memory first. The rotation of the backups runs only after a successful replacement, so a failed replacement deletes nothing.
 * An import is never refused because of its backup (docs/operations.md), a restore is: it may read the very backup it replaces.
 */
final readonly class ConfigurationReplacer
{
    public function __construct(
        private MapConfigurationImporter $mapConfigurationImporter,
        private MapDefinitionRepository $mapDefinitionRepository,
        private ConfigurationBackupRecorder $configurationBackupRecorder,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $expectedConfigurationFingerprint the fingerprint of the configuration the preview was built on
     */
    public function import(string $plainConfigurationJson, string $expectedConfigurationFingerprint): ConfigurationReplacementOutcome
    {
        return $this->replace(ConfigurationReplacementKind::Import, $plainConfigurationJson, false, $expectedConfigurationFingerprint);
    }

    /**
     * @param bool        $allowRestoreWithoutBackupOfUnreadableConfiguration restores even when the current configuration holds an object that cannot be decrypted, which is then lost
     * @param string|null $expectedConfigurationFingerprint                   the fingerprint of the configuration the preview was built on; null when no preview was shown
     */
    public function restore(
        string $plainConfigurationJson,
        bool $allowRestoreWithoutBackupOfUnreadableConfiguration = false,
        ?string $expectedConfigurationFingerprint = null,
    ): ConfigurationReplacementOutcome {
        return $this->replace(
            ConfigurationReplacementKind::Restore,
            $plainConfigurationJson,
            $allowRestoreWithoutBackupOfUnreadableConfiguration,
            $expectedConfigurationFingerprint,
        );
    }

    /**
     * A failed replacement gives StorageFailed, never an exception: the EntityManager is then closed, so the caller answers with a message only.
     */
    private function replace(
        ConfigurationReplacementKind $replacementKind,
        string $plainConfigurationJson,
        bool $allowReplacementWithoutBackupOfUnreadableConfiguration,
        ?string $expectedConfigurationFingerprint,
    ): ConfigurationReplacementOutcome {
        $importAnalysis = $this->mapConfigurationImporter->analyseFileContents($plainConfigurationJson);
        if ($importAnalysis->hasErrors()) {
            return new ConfigurationReplacementOutcome(ConfigurationReplacementStatus::RefusedByValidation, $importAnalysis);
        }

        // Taken before the snapshot of the current configuration, so a change saved in between makes the replacement fail.
        $currentConfigurationFingerprint = $this->mapDefinitionRepository->computeConfigurationFingerprint();
        if (null !== $expectedConfigurationFingerprint && $expectedConfigurationFingerprint !== $currentConfigurationFingerprint) {
            return new ConfigurationReplacementOutcome(ConfigurationReplacementStatus::ConfigurationChanged, $importAnalysis);
        }

        $beforeReplacementRecording = $this->configurationBackupRecorder->record($replacementKind->getBeforeReplacementBackupReason());

        $refusalStatus = match ($beforeReplacementRecording->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            ConfigurationBackupRecordingStatus::EmptyConfiguration => null,
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => match ($replacementKind) {
                ConfigurationReplacementKind::Import => null,
                ConfigurationReplacementKind::Restore => $allowReplacementWithoutBackupOfUnreadableConfiguration
                    ? null
                    : ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration,
            },
            ConfigurationBackupRecordingStatus::Failed => match ($replacementKind) {
                ConfigurationReplacementKind::Import => null,
                ConfigurationReplacementKind::Restore => ConfigurationReplacementStatus::BeforeReplacementBackupFailed,
            },
        };

        if (null !== $refusalStatus) {
            return new ConfigurationReplacementOutcome($refusalStatus, $importAnalysis, $beforeReplacementRecording);
        }

        // replaceConfiguration() rethrows whatever fails inside its transaction, a listener's exception included.
        try {
            $this->mapConfigurationImporter->replaceConfiguration($importAnalysis, $currentConfigurationFingerprint);
        } catch (StaleConfigurationImportException) {
            return new ConfigurationReplacementOutcome(ConfigurationReplacementStatus::ConfigurationChanged, $importAnalysis, $beforeReplacementRecording);
        } catch (Throwable $exception) {
            $this->logger->error(sprintf($replacementKind->getFailureLogMessageFormat(), ThrowableLogDescriber::describe($exception)));

            return new ConfigurationReplacementOutcome(ConfigurationReplacementStatus::StorageFailed, $importAnalysis, $beforeReplacementRecording);
        }

        $afterReplacementRecording = $this->configurationBackupRecorder->record($replacementKind->getAfterReplacementBackupReason());

        return new ConfigurationReplacementOutcome(
            ConfigurationReplacementStatus::Replaced,
            $importAnalysis,
            $beforeReplacementRecording,
            $afterReplacementRecording,
        );
    }
}
