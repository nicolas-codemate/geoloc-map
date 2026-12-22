<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationBackupRecordingStatus: string
{
    case Created = 'created';
    case IdenticalToNewest = 'identical-to-newest';
    case EmptyConfiguration = 'empty-configuration';
    case UnreadableConfiguration = 'unreadable-configuration';
    case Failed = 'failed';

    public function hasFailed(): bool
    {
        return match ($this) {
            self::Created,
            self::IdenticalToNewest,
            self::EmptyConfiguration => false,
            self::UnreadableConfiguration,
            self::Failed => true,
        };
    }

    public function getFrenchLabel(): string
    {
        return match ($this) {
            self::Created => 'sauvegarde créée',
            self::IdenticalToNewest => 'configuration identique à la dernière sauvegarde, aucun fichier créé',
            self::EmptyConfiguration => 'aucune carte, aucun fichier créé',
            self::UnreadableConfiguration => 'échec, des objets ne peuvent pas être déchiffrés',
            self::Failed => "échec, l'erreur est journalisée",
        };
    }
}
