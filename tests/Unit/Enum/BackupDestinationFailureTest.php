<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationFailureScope;
use PHPUnit\Framework\TestCase;

class BackupDestinationFailureTest extends TestCase
{
    public function testCasesUseTheirLoggedValues(): void
    {
        $this->assertSame(
            [
                'unreachable',
                'authentication_refused',
                'private_key_unreadable',
                'host_fingerprint_mismatch',
                'directory_not_found',
                'permission_denied',
                'bucket_not_found',
                'mail_server_unreachable',
                'mail_authentication_refused',
                'mail_rejected',
                'recipient_rejected',
                'unexpected',
            ],
            array_map(static fn (BackupDestinationFailure $failure): string => $failure->value, BackupDestinationFailure::cases()),
        );
    }

    public function testEveryCaseHasItsFrenchDescription(): void
    {
        $descriptions = array_map(static fn (BackupDestinationFailure $failure): string => $failure->describeInFrench(), BackupDestinationFailure::cases());

        $this->assertSame(
            [
                'La destination est injoignable (hôte introuvable, connexion refusée ou délai dépassé). Vérifiez l\'hôte, le port et qu\'ils sont accessibles depuis le conteneur.',
                'L\'authentification a été refusée : vérifiez l\'identifiant et le mot de passe, la clé privée ou la clé d\'accès S3.',
                'La clé privée ne peut pas être lue : vérifiez le fichier monté et sa phrase de passe.',
                'L\'empreinte de la clé d\'hôte ne correspond pas à celle configurée : le serveur a changé de clé, ou ce n\'est pas le bon serveur.',
                'Le répertoire configuré est introuvable sur la destination : créez-le ou corrigez le chemin.',
                'Droits insuffisants ou espace plein : l\'écriture, la liste ou la suppression d\'un fichier a été refusée dans le répertoire ou le préfixe configuré.',
                'Le bucket est introuvable : vérifiez son nom, la région et le point d\'accès.',
                'Le serveur d\'envoi est injoignable (hôte introuvable, connexion refusée ou délai dépassé). Vérifiez MAILER_DSN et que le serveur est accessible depuis le conteneur.',
                'Le serveur d\'envoi a refusé l\'authentification : vérifiez l\'identifiant et le mot de passe de MAILER_DSN.',
                'Le serveur d\'envoi a refusé le message : vérifiez que l\'adresse d\'expéditeur est autorisée, les adresses des destinataires et la taille maximale des messages.',
                'Le serveur d\'envoi a refusé l\'adresse d\'au moins un destinataire : corrigez-la dans GEOLOC_BACKUP_EMAIL_RECIPIENTS. Les autres destinataires reçoivent leurs e-mails.',
                'L\'envoi a échoué pour une cause non reconnue : l\'erreur est journalisée.',
            ],
            $descriptions,
        );
    }

    public function testMailFailuresAreNotLimitedToOneBackup(): void
    {
        $this->assertNotSame(BackupDestinationFailureScope::Backup, BackupDestinationFailure::MailServerUnreachable->scope());
        $this->assertNotSame(BackupDestinationFailureScope::Backup, BackupDestinationFailure::MailAuthenticationRefused->scope());
        $this->assertNotSame(BackupDestinationFailureScope::Backup, BackupDestinationFailure::MailRejected->scope());
        $this->assertNotSame(BackupDestinationFailureScope::Backup, BackupDestinationFailure::RecipientRejected->scope());
    }

    public function testOnlyARejectedRecipientHasTheRecipientScope(): void
    {
        $failuresWithTheRecipientScope = array_filter(
            BackupDestinationFailure::cases(),
            static fn (BackupDestinationFailure $failure): bool => BackupDestinationFailureScope::Recipient === $failure->scope(),
        );

        $this->assertSame([BackupDestinationFailure::RecipientRejected], array_values($failuresWithTheRecipientScope));
    }

    public function testOnlyAPermissionDeniedOrAnUnexpectedFailureIsLimitedToOneBackup(): void
    {
        $failuresWithTheBackupScope = array_filter(
            BackupDestinationFailure::cases(),
            static fn (BackupDestinationFailure $failure): bool => BackupDestinationFailureScope::Backup === $failure->scope(),
        );

        $this->assertSame(
            [BackupDestinationFailure::PermissionDenied, BackupDestinationFailure::Unexpected],
            array_values($failuresWithTheBackupScope),
        );
    }
}
