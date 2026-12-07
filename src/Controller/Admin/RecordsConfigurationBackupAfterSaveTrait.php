<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;

/**
 * For an AbstractController that holds the ConfigurationBackupRecorder in $configurationBackupRecorder.
 * Call it once the save is committed, never on a refused or failed save.
 */
trait RecordsConfigurationBackupAfterSaveTrait
{
    private const string BACKUP_FAILED_AFTER_SAVE_MESSAGE = "Les modifications sont enregistrées, mais la sauvegarde automatique a échoué : l'erreur est journalisée.";

    private function recordConfigurationBackupAfterSave(ConfigurationBackupReason $reason): void
    {
        $configurationBackupRecording = $this->configurationBackupRecorder->record($reason);

        $backupFailed = match ($configurationBackupRecording->status) {
            ConfigurationBackupRecordingStatus::Created,
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            ConfigurationBackupRecordingStatus::EmptyConfiguration => false,
            ConfigurationBackupRecordingStatus::UnreadableConfiguration,
            ConfigurationBackupRecordingStatus::Failed => true,
        };

        if ($backupFailed) {
            $this->addFlash('warning', self::BACKUP_FAILED_AFTER_SAVE_MESSAGE);
        }
    }
}
