<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationRestoreStatus;

final readonly class ConfigurationRestoreOutcome
{
    /**
     * @param ConfigurationBackupRecording|null $beforeRestoreRecording null when the restored contents are refused by the validation, or when the configuration changed since the preview
     * @param ConfigurationBackupRecording|null $afterRestoreRecording  set only when the configuration is restored
     */
    public function __construct(
        public ConfigurationRestoreStatus $status,
        public MapConfigurationImportAnalysis $analysis,
        public ?ConfigurationBackupRecording $beforeRestoreRecording = null,
        public ?ConfigurationBackupRecording $afterRestoreRecording = null,
    ) {
    }
}
