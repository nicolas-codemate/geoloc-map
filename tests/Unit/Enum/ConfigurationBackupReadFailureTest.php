<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\ConfigurationBackupReadFailure;
use PHPUnit\Framework\TestCase;

class ConfigurationBackupReadFailureTest extends TestCase
{
    public function testEveryCaseHasItsFrenchDescription(): void
    {
        $descriptions = array_map(
            static fn (ConfigurationBackupReadFailure $failure): string => $failure->describeInFrench(),
            ConfigurationBackupReadFailure::cases(),
        );

        $this->assertSame(
            [
                "La sauvegarde n'existe plus : son fichier a été supprimé.",
                'La sauvegarde ne peut pas être lue : vérifiez les droits de son fichier et du dossier des sauvegardes sur le serveur.',
                'La sauvegarde ne peut pas être déchiffrée : elle est altérée ou chiffrée avec une autre clé que celle de cette instance.',
            ],
            $descriptions,
        );
    }
}
