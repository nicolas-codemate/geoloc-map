<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationBackupReason: string
{
    case Modification = 'modification';
    case Import = 'import';
    case BeforeRestore = 'before-restore';
    case Restore = 'restore';
    case Manual = 'manual';
    case Initial = 'initial';
    case Scheduled = 'scheduled';

    public function getFrenchLabel(): string
    {
        return match ($this) {
            self::Modification => 'Modification',
            self::Import => 'Import',
            self::BeforeRestore => 'Avant restauration',
            self::Restore => 'Restauration',
            self::Manual => 'Manuel',
            self::Initial => 'Initial',
            self::Scheduled => 'Planifiée',
        };
    }

    /**
     * Each restore keeps its own snapshot of the configuration it replaces, even when the newest snapshot holds the same contents.
     */
    public function skipsSnapshotIdenticalToNewest(): bool
    {
        return match ($this) {
            self::BeforeRestore => false,
            self::Modification, self::Import, self::Restore, self::Manual, self::Initial, self::Scheduled => true,
        };
    }
}
