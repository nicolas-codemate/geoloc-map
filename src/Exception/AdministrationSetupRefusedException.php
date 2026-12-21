<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\AdministrationSetupRefusalReason;
use RuntimeException;

/**
 * Its message is shown as is on the setup page.
 */
class AdministrationSetupRefusedException extends RuntimeException
{
    private function __construct(public readonly AdministrationSetupRefusalReason $reason)
    {
        parent::__construct(self::describe($reason));
    }

    public static function because(AdministrationSetupRefusalReason $reason): self
    {
        return new self($reason);
    }

    public static function describe(AdministrationSetupRefusalReason $reason): string
    {
        return match ($reason) {
            AdministrationSetupRefusalReason::RequirementsChanged => "La configuration a changé depuis l'affichage de cette page.",
            AdministrationSetupRefusalReason::AnotherSetupInProgress => "Une autre configuration est en cours d'enregistrement. Réessayez dans quelques secondes.",
            AdministrationSetupRefusalReason::InvalidEncryptionKey => "Cette clé n'est pas valide. Une clé compte 43 caractères\u{202F}: des lettres, des chiffres, «\u{202F}-\u{202F}» et «\u{202F}_\u{202F}».",
            AdministrationSetupRefusalReason::EncryptionKeyDoesNotDecryptStoredData => 'Cette clé ne déchiffre pas les données déjà enregistrées.',
            AdministrationSetupRefusalReason::NothingWritten => "La configuration n'a pas pu être enregistrée. Rien n'a été écrit. Consultez les logs du conteneur.",
            AdministrationSetupRefusalReason::UnusableEncryptionKeyFile => "Le fichier encryption.key du volume de données existe, mais ne contient pas de clé utilisable. Cette page ne le remplace jamais : corrigez-le ou retirez-le, puis rechargez cette page.",
            AdministrationSetupRefusalReason::OnlyEncryptionKeyWritten => 'La clé de chiffrement est enregistrée, mais pas le mot de passe. Consultez les logs du conteneur, puis saisissez de nouveau le mot de passe.',
        };
    }
}
