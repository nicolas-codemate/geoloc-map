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
     * The restore rotates once the configuration is replaced, so a failed restore never deletes the snapshot it restores.
     */
    public function deletesBackupsBeyondTheRetention(): bool
    {
        return match ($this) {
            self::BeforeRestore => false,
            self::Modification, self::Import, self::Restore, self::Manual, self::Initial, self::Scheduled => true,
        };
    }
}
