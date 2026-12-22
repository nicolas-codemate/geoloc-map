<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationBackupReadFailure
{
    case NotFound;
    case CannotBeRead;
    case CannotBeDecrypted;

    public function describeInFrench(): string
    {
        return match ($this) {
            self::NotFound => "La sauvegarde n'existe plus : son fichier a été supprimé.",
            self::CannotBeRead => 'La sauvegarde ne peut pas être lue : vérifiez les droits de son fichier et du dossier des sauvegardes sur le serveur.',
            self::CannotBeDecrypted => 'La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance.',
        };
    }
}
