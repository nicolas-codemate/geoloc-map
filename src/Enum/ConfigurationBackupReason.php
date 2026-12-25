<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationBackupReason: string
{
    case Modification = 'modification';
    case Import = 'import';
    case BeforeImport = 'before-import';
    case BeforeDeletion = 'before-deletion';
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
            self::BeforeImport => 'Avant import',
            self::BeforeDeletion => 'Avant suppression',
            self::BeforeRestore => 'Avant restauration',
            self::Restore => 'Restauration',
            self::Manual => 'Manuel',
            self::Initial => 'Initial',
            self::Scheduled => 'Planifiée',
        };
    }

    /**
     * Completes the log line of a failed recording: what becomes of the change it was recorded for.
     */
    public function describeConsequenceOfAFailedRecording(): string
    {
        return match ($this) {
            self::Modification, self::Import, self::Restore, self::Initial => 'the configuration itself is saved',
            self::BeforeImport => 'the import goes on without it',
            self::BeforeDeletion => 'the deletion goes on without it',
            self::BeforeRestore => 'the restore is refused',
            self::Manual, self::Scheduled => 'the configuration is not affected',
        };
    }

    /**
     * A backup taken before an import, a deletion or a restore leaves the rotation to the recording after the change, so a failed change deletes no backup, not even the one a restore reads.
     */
    public function deletesBackupsBeyondTheRetention(): bool
    {
        return match ($this) {
            self::BeforeImport, self::BeforeDeletion, self::BeforeRestore => false,
            self::Modification, self::Import, self::Restore, self::Manual, self::Initial, self::Scheduled => true,
        };
    }
}
