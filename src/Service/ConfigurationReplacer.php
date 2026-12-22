<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementKind;
use App\Enum\ConfigurationReplacementStatus;
use App\Exception\StaleConfigurationImportException;
use App\Model\ConfigurationReplacementResult;
use App\Model\MapConfigurationImportAnalysisResult;
use App\Repository\MapDefinitionRepository;
use App\Security\ThrowableLogDescriber;
use Doctrine\DBAL\Exception as DatabaseException;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Replaces the stored configuration with a backup, an uploaded file or GEOLOC_OBJECTS, after writing a backup of the configuration it replaces.
 * The caller reads the whole source into memory first. The rotation of the backups runs only after a successful replacement, so a failed replacement deletes nothing.
 * An import is never refused because of its backup (docs/operations.md), a restore is: it may read the very backup it replaces.
 */
#[WithMonologChannel('configuration_backup')]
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
    public function import(string $plainConfigurationJson, string $expectedConfigurationFingerprint): ConfigurationReplacementResult
    {
        return $this->replace(
            ConfigurationReplacementKind::Import,
            $this->mapConfigurationImporter->analyseFileContents($plainConfigurationJson),
            false,
            $expectedConfigurationFingerprint,
        );
    }

    /**
     * Stores the maps of GEOLOC_OBJECTS the way json mode served them, the values the strict import refuses included.
     *
     * @param MapConfigurationImportAnalysisResult $tolerantAnalysisResult           the analysis of GeolocObjectsImportProposalReader
     * @param string                               $expectedConfigurationFingerprint the fingerprint of the empty base the proposal was read on
     */
    public function importGeolocObjects(MapConfigurationImportAnalysisResult $tolerantAnalysisResult, string $expectedConfigurationFingerprint): ConfigurationReplacementResult
    {
        $replacementResult = $this->replace(ConfigurationReplacementKind::GeolocObjectsImport, $tolerantAnalysisResult, false, $expectedConfigurationFingerprint);

        if (ConfigurationReplacementStatus::Replaced === $replacementResult->status) {
            foreach ($tolerantAnalysisResult->warnings as $importWarning) {
                $this->logger->warning(sprintf('GEOLOC_OBJECTS imported with a warning: %s', $importWarning));
            }
        }

        return $replacementResult;
    }

    /**
     * @param bool        $allowRestoreWithoutBackupOfUnreadableConfiguration restores even when the current configuration holds an object that cannot be decrypted, which is then lost
     * @param string|null $expectedConfigurationFingerprint                   the fingerprint of the configuration the preview was built on; null when no preview was shown
     */
    public function restore(
        string $plainConfigurationJson,
        bool $allowRestoreWithoutBackupOfUnreadableConfiguration = false,
        ?string $expectedConfigurationFingerprint = null,
    ): ConfigurationReplacementResult {
        return $this->replace(
            ConfigurationReplacementKind::Restore,
            $this->mapConfigurationImporter->analyseBackupContents($plainConfigurationJson),
            $allowRestoreWithoutBackupOfUnreadableConfiguration,
            $expectedConfigurationFingerprint,
        );
    }

    /**
     * A failed replacement gives StorageFailed, never an exception: the EntityManager is then closed, so the caller answers with a message only.
     */
    private function replace(
        ConfigurationReplacementKind $replacementKind,
        MapConfigurationImportAnalysisResult $importAnalysisResult,
        bool $allowReplacementWithoutBackupOfUnreadableConfiguration,
        ?string $expectedConfigurationFingerprint,
    ): ConfigurationReplacementResult {
        if ($importAnalysisResult->hasErrors()) {
            return new ConfigurationReplacementResult(ConfigurationReplacementStatus::RefusedByValidation, $importAnalysisResult);
        }

        // Taken before the backup of the current configuration, so a change saved in between makes the replacement fail.
        try {
            $currentConfigurationFingerprint = $this->mapDefinitionRepository->computeConfigurationFingerprint();
        } catch (DatabaseException $exception) {
            $this->logFailure($replacementKind, $exception);

            return new ConfigurationReplacementResult(ConfigurationReplacementStatus::StorageFailed, $importAnalysisResult);
        }

        if (null !== $expectedConfigurationFingerprint && $expectedConfigurationFingerprint !== $currentConfigurationFingerprint) {
            return new ConfigurationReplacementResult(ConfigurationReplacementStatus::ConfigurationChanged, $importAnalysisResult);
        }

        $beforeReplacementRecordingResult = $this->configurationBackupRecorder->record($replacementKind->getBeforeReplacementBackupReason());

        $refusalStatus = match ($beforeReplacementRecordingResult->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            ConfigurationBackupRecordingStatus::EmptyConfiguration => null,
            ConfigurationBackupRecordingStatus::UnreadableConfiguration => match ($replacementKind) {
                ConfigurationReplacementKind::Import, ConfigurationReplacementKind::GeolocObjectsImport => null,
                ConfigurationReplacementKind::Restore => $allowReplacementWithoutBackupOfUnreadableConfiguration
                    ? null
                    : ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration,
            },
            ConfigurationBackupRecordingStatus::Failed => match ($replacementKind) {
                ConfigurationReplacementKind::Import, ConfigurationReplacementKind::GeolocObjectsImport => null,
                ConfigurationReplacementKind::Restore => ConfigurationReplacementStatus::BeforeReplacementBackupFailed,
            },
        };

        if (null !== $refusalStatus) {
            return new ConfigurationReplacementResult($refusalStatus, $importAnalysisResult, $beforeReplacementRecordingResult);
        }

        // replaceConfiguration() rethrows whatever fails inside its transaction, a listener's exception included.
        try {
            $this->mapConfigurationImporter->replaceConfiguration($importAnalysisResult, $currentConfigurationFingerprint);
        } catch (StaleConfigurationImportException) {
            return new ConfigurationReplacementResult(ConfigurationReplacementStatus::ConfigurationChanged, $importAnalysisResult, $beforeReplacementRecordingResult);
        } catch (Throwable $exception) {
            $this->logFailure($replacementKind, $exception);

            return new ConfigurationReplacementResult(ConfigurationReplacementStatus::StorageFailed, $importAnalysisResult, $beforeReplacementRecordingResult);
        }

        $afterReplacementRecordingResult = $this->configurationBackupRecorder->record($replacementKind->getAfterReplacementBackupReason());

        return new ConfigurationReplacementResult(
            ConfigurationReplacementStatus::Replaced,
            $importAnalysisResult,
            $beforeReplacementRecordingResult,
            $afterReplacementRecordingResult,
        );
    }

    private function logFailure(ConfigurationReplacementKind $replacementKind, Throwable $exception): void
    {
        $this->logger->error(sprintf($replacementKind->getFailureLogMessageFormat(), ThrowableLogDescriber::describe($exception)));
    }
}
