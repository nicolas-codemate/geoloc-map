<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationReplacementKind
{
    case Import;
    case Restore;

    public function getBeforeReplacementBackupReason(): ConfigurationBackupReason
    {
        return match ($this) {
            self::Import => ConfigurationBackupReason::BeforeImport,
            self::Restore => ConfigurationBackupReason::BeforeRestore,
        };
    }

    public function getAfterReplacementBackupReason(): ConfigurationBackupReason
    {
        return match ($this) {
            self::Import => ConfigurationBackupReason::Import,
            self::Restore => ConfigurationBackupReason::Restore,
        };
    }

    public function getFailureLogMessageFormat(): string
    {
        return match ($this) {
            self::Import => 'Configuration import failed, nothing was replaced: %s',
            self::Restore => 'Configuration restore failed, nothing was replaced: %s',
        };
    }
}
