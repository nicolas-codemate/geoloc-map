<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * The messages never quote a value: an address is named by its rank, and MAILER_DSN holds a password.
 */
final class InvalidBackupEmailConfigurationException extends InvalidBackupDestinationException
{
    private const string DOCUMENTATION_POINTER = 'See docs/administration.md, section "By e-mail".';

    public static function invalidRecipient(int $rank): self
    {
        return self::forVariable('GEOLOC_BACKUP_EMAIL_RECIPIENTS', sprintf(
            'recipient %d is not a valid e-mail address. Give bare addresses such as "admin@example.com", separated by spaces, commas or line breaks, without a display name.',
            $rank,
        ));
    }

    public static function repeatedRecipient(int $rank): self
    {
        return self::forVariable('GEOLOC_BACKUP_EMAIL_RECIPIENTS', sprintf('recipient %d is already given earlier in the list. Remove it.', $rank));
    }

    public static function missingSender(): self
    {
        return self::forVariable('GEOLOC_BACKUP_EMAIL_SENDER', 'it is empty while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set. Give the address the backups are sent from, such as "geoloc-map@example.com": most mail servers refuse an unknown sender.');
    }

    public static function invalidSender(): self
    {
        return self::forVariable('GEOLOC_BACKUP_EMAIL_SENDER', 'it is not a valid e-mail address. Give a bare address such as "geoloc-map@example.com", without a display name.');
    }

    public static function invalidMailerDsn(): self
    {
        return self::forVariable('MAILER_DSN', 'it is not a valid mailer DSN. Give a DSN such as "smtp://user:password@smtp.example.com:587", and percent-encode the reserved characters of the user name and the password.');
    }

    public static function mailerDsnSendsNothing(): self
    {
        return self::forVariable('MAILER_DSN', 'it sends no mail ("null://null" is the default value) while GEOLOC_BACKUP_EMAIL_RECIPIENTS is set. Give the DSN of a mail server, such as "smtp://user:password@smtp.example.com:587".');
    }

    private static function forVariable(string $variableName, string $reason): self
    {
        return new self(sprintf('%s: %s %s', $variableName, $reason, self::DOCUMENTATION_POINTER));
    }
}
