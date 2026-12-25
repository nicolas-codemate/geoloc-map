<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\ConfigurationReplacementStatus;
use LogicException;

final readonly class ConfigurationReplacementResult
{
    /**
     * @param ConfigurationBackupRecordingResult|null $beforeReplacementRecordingResult null when the contents are refused by the validation, when the configuration changed since the preview, or when the base cannot be read
     * @param ConfigurationBackupRecordingResult|null $afterReplacementRecordingResult  set only when the configuration is replaced
     */
    public function __construct(
        public ConfigurationReplacementStatus $status,
        public MapConfigurationImportAnalysisResult $analysisResult,
        public ?ConfigurationBackupRecordingResult $beforeReplacementRecordingResult = null,
        public ?ConfigurationBackupRecordingResult $afterReplacementRecordingResult = null,
    ) {
    }

    public function getBeforeReplacementRecordingResult(): ConfigurationBackupRecordingResult
    {
        return $this->beforeReplacementRecordingResult
            ?? throw new LogicException(sprintf('A replacement with the status %s has no before-replacement recording result.', $this->status->name));
    }

    public function getAfterReplacementRecordingResult(): ConfigurationBackupRecordingResult
    {
        return $this->afterReplacementRecordingResult
            ?? throw new LogicException(sprintf('A replacement with the status %s has no after-replacement recording result.', $this->status->name));
    }
}
