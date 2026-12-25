<?php

declare(strict_types=1);

namespace App\Enum;

enum BackupDestinationType: string
{
    case Sftp = 'sftp';
    case S3 = 's3';
    case Email = 'email';

    public function getFrenchLabel(): string
    {
        return match ($this) {
            self::Sftp => 'SFTP',
            self::S3 => 'Stockage S3',
            self::Email => 'E-mail',
        };
    }

    public function getTestButtonFrenchLabel(): string
    {
        return match ($this) {
            self::Sftp, self::S3 => 'Tester la destination',
            self::Email => 'Envoyer un e-mail de test',
        };
    }

    /**
     * Tells whether an entry of GEOLOC_BACKUP_DESTINATIONS can create it.
     */
    public function isConfiguredByUrl(): bool
    {
        return match ($this) {
            self::Sftp, self::S3 => true,
            self::Email => false,
        };
    }
}
