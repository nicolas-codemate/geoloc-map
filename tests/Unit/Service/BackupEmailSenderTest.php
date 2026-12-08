<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\BackupDestinationType;
use App\Enum\ConfigurationBackupReason;
use App\Mailer\SmtpSendDeadline;
use App\Model\BackupDestination;
use App\Model\BackupDestinationTimeBudget;
use App\Model\EmailConnectionSettings;
use App\Model\S3ConnectionSettings;
use App\Service\BackupEmailSender;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use App\Service\ContentEncrypter;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupEmailSenderBuilder;
use App\Tests\Support\ProgrammableMailerTransport;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Address;

class BackupEmailSenderTest extends TestCase
{
    private const string CLOCK_NOW = '2026-12-07 10:00:00';

    /**
     * @return iterable<string, array{Closure(BackupEmailSender, BackupDestination, ConfigurationBackup): void}>
     */
    public static function sendBoundByTheTimeLimitProvider(): iterable
    {
        yield 'test e-mail' => [
            static function (BackupEmailSender $sender, BackupDestination $destination): void {
                $sender->sendTestEmail($destination, 'ops@example.com');
            },
        ];
        yield 'snapshot of a run whose time budget is larger than the limit' => [
            static function (BackupEmailSender $sender, BackupDestination $destination, ConfigurationBackup $backup): void {
                $timeBudgetLargerThanTheLimit = BackupDestinationTimeBudget::startingAt(new DateTimeImmutable(self::CLOCK_NOW, new DateTimeZone('UTC')), 10);
                $sender->sendSnapshot($destination, 'ops@example.com', $backup, 'encrypted bytes', $timeBudgetLargerThanTheLimit);
            },
        ];
        yield 'snapshot of a run without time budget' => [
            static function (BackupEmailSender $sender, BackupDestination $destination, ConfigurationBackup $backup): void {
                $sender->sendSnapshot($destination, 'ops@example.com', $backup, 'encrypted bytes', BackupDestinationTimeBudget::unlimited());
            },
        ];
    }

    /**
     * @param Closure(BackupEmailSender, BackupDestination, ConfigurationBackup): void $sendEmail
     */
    #[DataProvider('sendBoundByTheTimeLimitProvider')]
    public function testTheSendIsBoundByTheTimeLimit(Closure $sendEmail): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();
        $secondsLeftSeenBySends = [];
        $mailerTransport = $this->createTransportRecordingTheSecondsLeft($smtpSendDeadline, $secondsLeftSeenBySends);

        $sendEmail($this->createSender($mailerTransport, smtpSendDeadline: $smtpSendDeadline), $this->createEmailDestination(), $this->createBackup());

        $this->assertCount(1, $secondsLeftSeenBySends);
        $this->assertGreaterThan(7.9, $secondsLeftSeenBySends[0]);
        $this->assertLessThanOrEqual(8.0, $secondsLeftSeenBySends[0]);
        $this->assertNull($smtpSendDeadline->findSecondsLeft());
    }

    public function testASnapshotEmailIsBoundByWhatIsLeftOfTheTimeBudget(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();
        $secondsLeftSeenBySends = [];
        $mailerTransport = $this->createTransportRecordingTheSecondsLeft($smtpSendDeadline, $secondsLeftSeenBySends);

        $this->createSender($mailerTransport, smtpSendDeadline: $smtpSendDeadline)
            ->sendSnapshot($this->createEmailDestination(), 'ops@example.com', $this->createBackup(), 'encrypted bytes', $this->createTimeBudgetWithThreeSecondsLeft());

        $this->assertCount(1, $secondsLeftSeenBySends);
        $this->assertGreaterThan(2.9, $secondsLeftSeenBySends[0]);
        $this->assertLessThanOrEqual(3.0, $secondsLeftSeenBySends[0]);
    }

    public function testTheTimeLimitIsClearedWhenTheSendFails(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());
        $mailerTransport->failSendsWith(new TransportException('Connection could not be established'));

        try {
            $this->createSender($mailerTransport, smtpSendDeadline: $smtpSendDeadline)->sendTestEmail($this->createEmailDestination(), 'ops@example.com');
            $this->fail('The transport failure must reach the caller.');
        } catch (TransportException) {
            $this->assertNull($smtpSendDeadline->findSecondsLeft());
        }
    }

    public function testTheTestEmailHasNoAttachmentAndSaysItIsATest(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());

        $this->createSender($mailerTransport)->sendTestEmail($this->createEmailDestination(), 'ops@example.com');

        $sentEmails = $mailerTransport->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $this->assertSame('Test de l\'envoi des sauvegardes geoloc-map – carte.example.fr', $sentEmails[0]->getSubject());
        $this->assertStringContainsString('e-mail de test', (string) $sentEmails[0]->getTextBody());
        $this->assertStringContainsString('Instance : carte.example.fr', (string) $sentEmails[0]->getTextBody());
        $this->assertSame([], $sentEmails[0]->getAttachments());
    }

    public function testADestinationWithoutEmailSettingsIsRefused(): void
    {
        $destinationWithoutEmailSettings = new BackupDestination(1, BackupDestinationType::S3, 'host', '/bucket', new S3ConnectionSettings('bucket', '', 'eu-west-3', null, false, 'key', 'secret'));

        $this->expectException(LogicException::class);

        $this->createSender(new ProgrammableMailerTransport(new NullTransport()))->sendTestEmail($destinationWithoutEmailSettings, 'ops@example.com');
    }

    public function testTheEmailIsSentToTheGivenRecipientOnly(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());
        $destinationWithTwoRecipients = $this->createEmailDestination(['ops@example.com', 'tech@example.com']);
        $sender = $this->createSender($mailerTransport);

        $sender->sendSnapshot($destinationWithTwoRecipients, 'tech@example.com', $this->createBackup(), 'encrypted bytes', BackupDestinationTimeBudget::unlimited());
        $sender->sendTestEmail($destinationWithTwoRecipients, 'ops@example.com');

        $sentEmails = $mailerTransport->listSentEmails();
        $this->assertCount(2, $sentEmails);
        $this->assertSame(['tech@example.com'], array_map(static fn (Address $address): string => $address->getAddress(), $sentEmails[0]->getTo()));
        $this->assertSame(['ops@example.com'], array_map(static fn (Address $address): string => $address->getAddress(), $sentEmails[1]->getTo()));
    }

    public function testTheTestEmailDoesNotAddressSeveralRecipients(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());

        $this->createSender($mailerTransport)->sendTestEmail($this->createEmailDestination(), 'ops@example.com');

        $this->assertStringContainsString('cette adresse', (string) $mailerTransport->listSentEmails()[0]->getTextBody());
        $this->assertStringNotContainsString('ces destinataires', (string) $mailerTransport->listSentEmails()[0]->getTextBody());
    }

    public function testAnAddressThatIsNotARecipientOfTheDestinationIsRefused(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());

        try {
            $this->createSender($mailerTransport)->sendSnapshot($this->createEmailDestination(), 'stranger@example.org', $this->createBackup(), 'encrypted bytes', BackupDestinationTimeBudget::unlimited());
            $this->fail('An address outside the recipients must be refused.');
        } catch (LogicException) {
            $this->assertSame([], $mailerTransport->listSentEmails());
        }
    }

    public function testASnapshotEmailNamesTheDateInTheZoneOfTheClock(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());

        $this->createSender($mailerTransport, 'Europe/Paris')->sendSnapshot($this->createEmailDestination(), 'ops@example.com', $this->createBackup(), 'encrypted bytes', BackupDestinationTimeBudget::unlimited());

        $sentEmail = $mailerTransport->listSentEmails()[0];
        $this->assertStringContainsString('Date : 07/12/2026 10:00:00 (Europe/Paris)', (string) $sentEmail->getTextBody());
        $this->assertStringContainsString('Cartes : 2', (string) $sentEmail->getTextBody());
        $this->assertSame('encrypted bytes', $sentEmail->getAttachments()[0]->getBody());
        $this->assertSame('20261207T090000.000000Z-manual-2maps.json.enc', $sentEmail->getAttachments()[0]->getFilename());
    }

    private function createSender(ProgrammableMailerTransport $mailerTransport, string $timeZoneName = 'UTC', ?SmtpSendDeadline $smtpSendDeadline = null): BackupEmailSender
    {
        $unusedGeolocDataDirectoryProvider = static fn (): GeolocDataDirectory => throw new LogicException('The data directory is never read.');
        $configurationBackupStore = new ConfigurationBackupStore(
            new FileEncrypter(new ContentEncrypter($this->createStub(EnvelopeEncrypterInterface::class), $this->createStub(EnvelopeDecrypterInterface::class)), new Filesystem()),
            new Filesystem(),
            new OwnerOnlyFileWriter(new Filesystem()),
            new MockClock(),
            $unusedGeolocDataDirectoryProvider,
        );

        return BackupEmailSenderBuilder::build($configurationBackupStore, new MockClock(self::CLOCK_NOW, $timeZoneName), $mailerTransport, $smtpSendDeadline);
    }

    private function createBackup(): ConfigurationBackup
    {
        return new ConfigurationBackup(
            '20261207T090000.000000Z-manual-2maps',
            new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC')),
            ConfigurationBackupReason::Manual,
            2,
            10,
        );
    }

    private function createTimeBudgetWithThreeSecondsLeft(): BackupDestinationTimeBudget
    {
        return BackupDestinationTimeBudget::startingAt(new DateTimeImmutable('2026-12-07 09:59:53', new DateTimeZone('UTC')), 10);
    }

    /**
     * @param list<float|null> $secondsLeftSeenBySends filled at each send
     */
    private function createTransportRecordingTheSecondsLeft(SmtpSendDeadline $smtpSendDeadline, array &$secondsLeftSeenBySends): ProgrammableMailerTransport
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());
        $mailerTransport->runBeforeEachSend(static function () use ($smtpSendDeadline, &$secondsLeftSeenBySends): void {
            $secondsLeftSeenBySends[] = $smtpSendDeadline->findSecondsLeft();
        });

        return $mailerTransport;
    }

    /**
     * @param list<string> $recipientAddresses
     */
    private function createEmailDestination(array $recipientAddresses = ['ops@example.com']): BackupDestination
    {
        return new BackupDestination(
            1,
            BackupDestinationType::Email,
            implode(',', $recipientAddresses),
            '',
            new EmailConnectionSettings($recipientAddresses, 'geoloc-map@example.fr'),
        );
    }
}
