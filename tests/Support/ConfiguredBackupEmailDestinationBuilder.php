<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\ConfiguredBackupEmailDestination;
use Symfony\Component\Mailer\Transport;

final class ConfiguredBackupEmailDestinationBuilder
{
    public const string USABLE_MAILER_DSN = 'smtp://mail-user:mail-password@smtp.example.com:587';

    public static function buildInactive(): ConfiguredBackupEmailDestination
    {
        return self::build('', '');
    }

    public static function build(string $recipients, string $sender, string $mailerDsn = self::USABLE_MAILER_DSN): ConfiguredBackupEmailDestination
    {
        return new ConfiguredBackupEmailDestination(
            $recipients,
            $sender,
            $mailerDsn,
            new Transport(Transport::getDefaultFactories()),
        );
    }
}
