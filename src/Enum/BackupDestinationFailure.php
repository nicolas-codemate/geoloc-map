<?php

declare(strict_types=1);

namespace App\Enum;

enum BackupDestinationFailure: string
{
    case Unreachable = 'unreachable';
    case AuthenticationRefused = 'authentication_refused';
    case PrivateKeyUnreadable = 'private_key_unreadable';
    case HostFingerprintMismatch = 'host_fingerprint_mismatch';
    case DirectoryNotFound = 'directory_not_found';
    case PermissionDenied = 'permission_denied';
    case BucketNotFound = 'bucket_not_found';
    case MailServerUnreachable = 'mail_server_unreachable';
    case MailAuthenticationRefused = 'mail_authentication_refused';
    case MailRejected = 'mail_rejected';
    case RecipientRejected = 'recipient_rejected';
    case Unexpected = 'unexpected';

    /**
     * False when the failure may come from one snapshot only, such as a file that cannot be read or a refused write.
     */
    public function concernsTheWholeDestination(): bool
    {
        return match ($this) {
            self::Unreachable,
            self::AuthenticationRefused,
            self::PrivateKeyUnreadable,
            self::HostFingerprintMismatch,
            self::DirectoryNotFound,
            self::BucketNotFound,
            self::MailServerUnreachable,
            self::MailAuthenticationRefused,
            self::MailRejected,
            self::RecipientRejected => true,
            self::PermissionDenied,
            self::Unexpected => false,
        };
    }

    /**
     * True when the sending server refused the address of one recipient: the e-mails of the other recipients can still be sent.
     */
    public function concernsOneEmailRecipientOnly(): bool
    {
        return match ($this) {
            self::RecipientRejected => true,
            self::Unreachable,
            self::AuthenticationRefused,
            self::PrivateKeyUnreadable,
            self::HostFingerprintMismatch,
            self::DirectoryNotFound,
            self::PermissionDenied,
            self::BucketNotFound,
            self::MailServerUnreachable,
            self::MailAuthenticationRefused,
            self::MailRejected,
            self::Unexpected => false,
        };
    }

    /**
     * True when the failure may come from a refused recipient. Before the recipients were sent one e-mail each, a refused recipient failed the whole destination with MailRejected.
     */
    public function mayComeFromARefusedEmailRecipient(): bool
    {
        return match ($this) {
            self::MailRejected,
            self::RecipientRejected => true,
            self::Unreachable,
            self::AuthenticationRefused,
            self::PrivateKeyUnreadable,
            self::HostFingerprintMismatch,
            self::DirectoryNotFound,
            self::PermissionDenied,
            self::BucketNotFound,
            self::MailServerUnreachable,
            self::MailAuthenticationRefused,
            self::Unexpected => false,
        };
    }

    public function describeInFrench(): string
    {
        return match ($this) {
            self::Unreachable => 'La destination est injoignable (hôte introuvable, connexion refusée ou délai dépassé). Vérifiez l\'hôte, le port et qu\'ils sont accessibles depuis le conteneur.',
            self::AuthenticationRefused => 'L\'authentification a été refusée : vérifiez l\'identifiant et le mot de passe, la clé privée ou la clé d\'accès S3.',
            self::PrivateKeyUnreadable => 'La clé privée ne peut pas être lue : vérifiez le fichier monté et sa phrase de passe.',
            self::HostFingerprintMismatch => 'L\'empreinte de la clé d\'hôte ne correspond pas à celle configurée : le serveur a changé de clé, ou ce n\'est pas le bon serveur.',
            self::DirectoryNotFound => 'Le répertoire configuré est introuvable sur la destination : créez-le ou corrigez le chemin.',
            self::PermissionDenied => 'Droits insuffisants ou espace plein : l\'écriture, la liste ou la suppression d\'un fichier a été refusée dans le répertoire ou le préfixe configuré.',
            self::BucketNotFound => 'Le bucket est introuvable : vérifiez son nom, la région et le point d\'accès.',
            self::MailServerUnreachable => 'Le serveur d\'envoi est injoignable (hôte introuvable, connexion refusée ou délai dépassé). Vérifiez MAILER_DSN et que le serveur est accessible depuis le conteneur.',
            self::MailAuthenticationRefused => 'Le serveur d\'envoi a refusé l\'authentification : vérifiez l\'identifiant et le mot de passe de MAILER_DSN.',
            self::MailRejected => 'Le serveur d\'envoi a refusé le message : vérifiez que l\'adresse d\'expéditeur est autorisée, les adresses des destinataires et la taille maximale des messages.',
            self::RecipientRejected => 'Le serveur d\'envoi a refusé l\'adresse d\'au moins un destinataire : corrigez-la dans GEOLOC_BACKUP_EMAIL_RECIPIENTS. Les autres destinataires reçoivent leurs e-mails.',
            self::Unexpected => 'L\'envoi a échoué pour une cause non reconnue : l\'erreur est journalisée.',
        };
    }
}
