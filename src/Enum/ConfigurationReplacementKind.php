<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationReplacementKind
{
    case Import;
    case GeolocObjectsImport;
    case Restore;

    public function getBeforeReplacementBackupReason(): ConfigurationBackupReason
    {
        return match ($this) {
            self::Import, self::GeolocObjectsImport => ConfigurationBackupReason::BeforeImport,
            self::Restore => ConfigurationBackupReason::BeforeRestore,
        };
    }

    public function getAfterReplacementBackupReason(): ConfigurationBackupReason
    {
        return match ($this) {
            self::Import => ConfigurationBackupReason::Import,
            self::GeolocObjectsImport => ConfigurationBackupReason::Initial,
            self::Restore => ConfigurationBackupReason::Restore,
        };
    }

    public function getFailureLogMessageFormat(): string
    {
        return match ($this) {
            self::Import => 'Configuration import failed, nothing was replaced: %s',
            self::GeolocObjectsImport => 'GEOLOC_OBJECTS import failed, nothing was replaced: %s',
            self::Restore => 'Configuration restore failed, nothing was replaced: %s',
        };
    }
}
