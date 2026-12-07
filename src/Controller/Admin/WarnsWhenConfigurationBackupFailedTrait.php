<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Service\ConfigurationBackupRecording;

/**
 * For an AbstractController that records a backup once a save is committed.
 */
trait WarnsWhenConfigurationBackupFailedTrait
{
    private const string BACKUP_FAILED_AFTER_SAVE_MESSAGE = "Les modifications sont enregistrées, mais la sauvegarde automatique a échoué : l'erreur est journalisée.";

    private function warnWhenConfigurationBackupFailed(ConfigurationBackupRecording $configurationBackupRecording): void
    {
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
