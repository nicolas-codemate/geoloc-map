<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\BackupEmailInstanceName;
use App\Service\BackupEmailSender;
use App\Service\ConfigurationBackupStore;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

final class BackupEmailSenderBuilder
{
    public const string SERVER_NAME = 'https://carte.example.fr';

    public static function build(
        ConfigurationBackupStore $configurationBackupStore,
        ClockInterface $clock,
        ?TransportInterface $mailerTransport = null,
    ): BackupEmailSender {
        $mailerTransport ??= new NullTransport();

        return new BackupEmailSender(
            static fn (): TransportInterface => $mailerTransport,
            new BackupEmailInstanceName(self::SERVER_NAME),
            $configurationBackupStore,
            $clock,
        );
    }
}
