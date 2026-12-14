<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationReplacementStatus;
use LogicException;

final readonly class ConfigurationReplacementOutcome
{
    /**
     * @param ConfigurationBackupRecording|null $beforeReplacementRecording null when the contents are refused by the validation, or when the configuration changed since the preview
     * @param ConfigurationBackupRecording|null $afterReplacementRecording  set only when the configuration is replaced
     */
    public function __construct(
        public ConfigurationReplacementStatus $status,
        public MapConfigurationImportAnalysis $analysis,
        public ?ConfigurationBackupRecording $beforeReplacementRecording = null,
        public ?ConfigurationBackupRecording $afterReplacementRecording = null,
    ) {
    }

    public function getBeforeReplacementRecording(): ConfigurationBackupRecording
    {
        return $this->beforeReplacementRecording
            ?? throw new LogicException(sprintf('A replacement with the status %s has no before-replacement recording.', $this->status->name));
    }

    public function getAfterReplacementRecording(): ConfigurationBackupRecording
    {
        return $this->afterReplacementRecording
            ?? throw new LogicException(sprintf('A replacement with the status %s has no after-replacement recording.', $this->status->name));
    }
}
