<?php

declare(strict_types=1);

namespace App\Enum;

enum BackupDestinationType: string
{
    case Sftp = 'sftp';
    case S3 = 's3';

    public function getFrenchLabel(): string
    {
        return match ($this) {
            self::Sftp => 'SFTP',
            self::S3 => 'Stockage S3',
        };
    }
}
