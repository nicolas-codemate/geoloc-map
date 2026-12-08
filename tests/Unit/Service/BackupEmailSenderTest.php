<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\BackupDestinationType;
use App\Enum\ConfigurationBackupReason;
use App\Exception\BackupDestinationTimeBudgetSpentException;
use App\Exception\SmtpSendDeadlineReachedException;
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
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\NullTransport;

class BackupEmailSenderTest extends TestCase
{
    private const string CLOCK_NOW = '2026-12-07 10:00:00';

    public function testTheSendIsBoundByTheTimeLimitDuringATestEmail(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();
        $secondsLeftSeenBySends = [];
        $mailerTransport = $this->createTransportRecordingTheSecondsLeft($smtpSendDeadline, $secondsLeftSeenBySends);

        $this->createSender($mailerTransport, smtpSendDeadline: $smtpSendDeadline)->sendTestEmail($this->createEmailDestination());

        $this->assertCount(1, $secondsLeftSeenBySends);
        $this->assertGreaterThan(7.9, $secondsLeftSeenBySends[0]);
        $this->assertLessThanOrEqual(8.0, $secondsLeftSeenBySends[0]);
        $this->assertNull($smtpSendDeadline->findSecondsLeft());
    }

    public function testASnapshotEmailOfARunWithATimeBudgetIsBoundByTheTimeLimit(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();
        $secondsLeftSeenBySends = [];
        $mailerTransport = $this->createTransportRecordingTheSecondsLeft($smtpSendDeadline, $secondsLeftSeenBySends);

        $this->createSender($mailerTransport, smtpSendDeadline: $smtpSendDeadline)
            ->sendSnapshot($this->createEmailDestination(), $this->createBackup(), 'encrypted bytes', BackupDestinationTimeBudget::startingAt(new DateTimeImmutable(self::CLOCK_NOW, new DateTimeZone('UTC')), 10));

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
            ->sendSnapshot($this->createEmailDestination(), $this->createBackup(), 'encrypted bytes', $this->createTimeBudgetWithThreeSecondsLeft());

        $this->assertCount(1, $secondsLeftSeenBySends);
        $this->assertGreaterThan(2.9, $secondsLeftSeenBySends[0]);
        $this->assertLessThanOrEqual(3.0, $secondsLeftSeenBySends[0]);
    }

    public function testASnapshotEmailStoppedByTheEndOfTheTimeBudgetSaysTheTimeBudgetIsSpent(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());
        $mailerTransport->failSendsWith(new SmtpSendDeadlineReachedException());

        $this->expectException(BackupDestinationTimeBudgetSpentException::class);

        $this->createSender($mailerTransport)->sendSnapshot($this->createEmailDestination(), $this->createBackup(), 'encrypted bytes', $this->createTimeBudgetWithThreeSecondsLeft());
    }

    public function testASnapshotEmailStoppedByItsOwnTimeLimitIsAMailFailure(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());
        $mailerTransport->failSendsWith(new SmtpSendDeadlineReachedException());

        $this->expectException(SmtpSendDeadlineReachedException::class);

        $this->createSender($mailerTransport)
            ->sendSnapshot($this->createEmailDestination(), $this->createBackup(), 'encrypted bytes', BackupDestinationTimeBudget::startingAt(new DateTimeImmutable(self::CLOCK_NOW, new DateTimeZone('UTC')), 10));
    }

    public function testASnapshotEmailOfARunWithoutTimeBudgetHasNoTotalTimeLimitAndEachWaitIsLimited(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();
        $socketTimeoutBeforeTheSend = ini_get('default_socket_timeout');
        $secondsLeftSeenBySends = [];
        $socketTimeoutsSeenBySends = [];
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());
        $mailerTransport->runBeforeEachSend(static function () use ($smtpSendDeadline, &$secondsLeftSeenBySends, &$socketTimeoutsSeenBySends): void {
            $secondsLeftSeenBySends[] = $smtpSendDeadline->findSecondsLeft();
            $socketTimeoutsSeenBySends[] = ini_get('default_socket_timeout');
        });

        $this->createSender($mailerTransport, smtpSendDeadline: $smtpSendDeadline)
            ->sendSnapshot($this->createEmailDestination(), $this->createBackup(), 'encrypted bytes', BackupDestinationTimeBudget::unlimited());

        $this->assertSame([null], $secondsLeftSeenBySends);
        $this->assertSame(['8'], $socketTimeoutsSeenBySends);
        $this->assertSame($socketTimeoutBeforeTheSend, ini_get('default_socket_timeout'));
    }

    public function testTheTimeLimitIsClearedWhenTheSendFails(): void
    {
        $smtpSendDeadline = new SmtpSendDeadline();
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());
        $mailerTransport->failSendsWith(new TransportException('Connection could not be established'));

        try {
            $this->createSender($mailerTransport, smtpSendDeadline: $smtpSendDeadline)->sendTestEmail($this->createEmailDestination());
            $this->fail('The transport failure must reach the caller.');
        } catch (TransportException) {
            $this->assertNull($smtpSendDeadline->findSecondsLeft());
        }
    }

    public function testTheTestEmailHasNoAttachmentAndSaysItIsATest(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());

        $this->createSender($mailerTransport)->sendTestEmail($this->createEmailDestination());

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

        $this->createSender(new ProgrammableMailerTransport(new NullTransport()))->sendTestEmail($destinationWithoutEmailSettings);
    }

    public function testASnapshotEmailNamesTheDateInTheZoneOfTheClock(): void
    {
        $mailerTransport = new ProgrammableMailerTransport(new NullTransport());

        $this->createSender($mailerTransport, 'Europe/Paris')->sendSnapshot($this->createEmailDestination(), $this->createBackup(), 'encrypted bytes', BackupDestinationTimeBudget::unlimited());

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

    private function createEmailDestination(): BackupDestination
    {
        return new BackupDestination(
            1,
            BackupDestinationType::Email,
            'ops@example.com',
            '',
            new EmailConnectionSettings(['ops@example.com'], 'geoloc-map@example.fr'),
        );
    }
}
