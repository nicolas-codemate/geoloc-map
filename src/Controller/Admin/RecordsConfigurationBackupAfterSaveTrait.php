<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;

/**
 * For an AbstractController that holds the ConfigurationBackupRecorder in $configurationBackupRecorder.
 * Call it once the save is committed, never on a refused or failed save.
 */
trait RecordsConfigurationBackupAfterSaveTrait
{
    use WarnsWhenConfigurationBackupFailedTrait;

    private function recordConfigurationBackupAfterSave(ConfigurationBackupReason $reason): void
    {
        $configurationBackupRecordingResult = $this->configurationBackupRecorder->record($reason);

        $this->warnWhenConfigurationBackupFailed($configurationBackupRecordingResult);
    }
}
