<?php

declare(strict_types=1);

namespace App\Tests\Integration\Mailer;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationType;
use App\Mailer\DeadlineBoundSocketStream;
use App\Mailer\SmtpSendDeadline;
use App\Model\BackupDestination;
use App\Model\EmailConnectionSettings;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\ConfigurationBackupStore;
use App\Tests\Support\BackupEmailSenderBuilder;
use App\Tests\Support\SlowSmtpServerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Email;

class DeadlineBoundSmtpSendTest extends KernelTestCase
{
    use SlowSmtpServerTrait;

    protected function setUp(): void
    {
        static::bootKernel();
    }

    protected function tearDown(): void
    {
        $this->stopSlowSmtpServer();

        parent::tearDown();
    }

    #[Group('slow')]
    public function testAnEmailIsAcceptedByAFastServerInsideTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0);

        $sentMessage = $this->sendWithin(2.0, $mailerTransport);

        $this->assertNotNull($sentMessage);
    }

    #[Group('slow')]
    public function testASlowServerEndsTheSendAtTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.5);

        $secondsTheSendTook = $this->measureFailedSendWithin(1.5, $mailerTransport);

        $secondsTheServerNeedsToFinish = 3.0;
        $this->assertGreaterThan(1.4, $secondsTheSendTook);
        $this->assertLessThan($secondsTheServerNeedsToFinish, $secondsTheSendTook);
    }

    #[Group('slow')]
    public function testASlowMultiLineReplyEndsTheSendAtTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0, secondsBetweenReplyLines: 1.2);

        $secondsTheSendTook = $this->measureFailedSendWithin(1.3, $mailerTransport);

        $secondsTheServerNeedsToFinish = 2.4;
        $this->assertGreaterThan(1.2, $secondsTheSendTook);
        $this->assertLessThan($secondsTheServerNeedsToFinish, $secondsTheSendTook);
    }

    #[Group('slow')]
    public function testAReplySentOneByteAtATimeEndsTheSendAtTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0, secondsBetweenReplyBytes: 0.1);

        $secondsTheSendTook = $this->measureFailedSendWithin(0.8, $mailerTransport);

        $secondsTheServerNeedsToFinish = 2.0;
        $this->assertGreaterThan(0.7, $secondsTheSendTook);
        $this->assertLessThan($secondsTheServerNeedsToFinish, $secondsTheSendTook);
    }

    #[Group('slow')]
    public function testAReplySentOneByteAtATimeIsReadWholeInsideTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0, secondsBetweenReplyBytes: 0.001);

        $sentMessage = $this->sendWithin(5.0, $mailerTransport);

        $this->assertNotNull($sentMessage);
        $this->assertStringContainsString('< 250 Ok: queued as 1A2B3C', $sentMessage->getDebug());
    }

    #[Group('slow')]
    public function testTheFailureOfTheDeadlineHoldsNoHostAndNoCode(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.5);

        $transportException = $this->runFailedSendWithin(1.0, $mailerTransport);

        $this->assertSame(0, $transportException->getCode());
        $this->assertStringNotContainsString('127.0.0.1', $transportException->getMessage());
        $this->assertStringNotContainsString('localhost', $transportException->getMessage());
    }

    #[Group('slow')]
    public function testTheFailureOfTheDeadlineBeforeTheConnectionHoldsNoHost(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0);

        $transportException = $this->runFailedSendWithin(0.0, $mailerTransport);

        $this->assertSame(0, $transportException->getCode());
        $this->assertStringNotContainsString('127.0.0.1', $transportException->getMessage());
    }

    #[Group('slow')]
    public function testASendOutsideTheDeadlineIsNotLimited(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.2);

        $sentMessage = $mailerTransport->send($this->createEmail());
        $mailerTransport->stop();

        $this->assertNotNull($sentMessage);
    }

    #[Group('slow')]
    public function testABackupEmailSentThroughTheTransportsOfTheMailerClosesTheSmtpConnection(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0);
        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);
        $backupEmailSender = BackupEmailSenderBuilder::build($configurationBackupStore, new MockClock(), new Transports([$mailerTransport]), $this->getSmtpSendDeadline());

        $backupEmailSender->sendTestEmail(new BackupDestination(1, BackupDestinationType::Email, 'ops@example.com', '', new EmailConnectionSettings(['ops@example.com'], 'geoloc@example.com')), 'ops@example.com');

        $dialogueAfterTheSend = $mailerTransport->getStream()->getDebug();
        $this->assertStringContainsString('> QUIT', $dialogueAfterTheSend);
        $this->assertStringContainsString('< 221 Bye', $dialogueAfterTheSend);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dsnWhoseSettingsMustBeKeptProvider(): iterable
    {
        yield 'smtp with every option' => ['smtp://user:pass@127.0.0.1:2525?require_tls=1&auto_tls=0&local_domain=example.org&timeout=3'];
        yield 'smtps' => ['smtps://127.0.0.1'];
        yield 'smtp without option' => ['smtp://127.0.0.1:25'];
    }

    #[DataProvider('dsnWhoseSettingsMustBeKeptProvider')]
    public function testTheTransportKeepsTheSettingsOfTheDsn(string $dsn): void
    {
        $vendorTransport = (new Transport([new EsmtpTransportFactory()]))->fromString($dsn);
        $this->assertInstanceOf(EsmtpTransport::class, $vendorTransport);

        $createdTransport = $this->createTransportFromDsn($dsn);

        $this->assertInstanceOf(DeadlineBoundSocketStream::class, $createdTransport->getStream());
        $this->assertSame($vendorTransport->getUsername(), $createdTransport->getUsername());
        $this->assertSame($vendorTransport->getPassword(), $createdTransport->getPassword());
        $this->assertSame($vendorTransport->isTlsRequired(), $createdTransport->isTlsRequired());
        $this->assertSame($vendorTransport->isAutoTls(), $createdTransport->isAutoTls());
        $this->assertSame($vendorTransport->getLocalDomain(), $createdTransport->getLocalDomain());
        $vendorStream = $vendorTransport->getStream();
        $createdStream = $createdTransport->getStream();
        $this->assertSame($vendorStream->isTLS(), $createdStream->isTLS());
        $this->assertSame($vendorStream->getPort(), $createdStream->getPort());
        $this->assertSame($vendorStream->getHost(), $createdStream->getHost());
    }

    /**
     * @return iterable<string, array{array<string, string>, BackupDestinationFailure}>
     */
    public static function smtpRefusalProvider(): iterable
    {
        yield 'recipient refused' => [['RCPT' => '550 5.1.1 No such user'], BackupDestinationFailure::RecipientRejected];
        yield 'recipient refused for now' => [['RCPT' => '450 4.2.0 Greylisted'], BackupDestinationFailure::MailRejected];
        yield 'sender refused' => [['MAIL' => '553 5.7.1 Sender address rejected'], BackupDestinationFailure::MailRejected];
        yield 'rate limit at the sender' => [['MAIL' => '421 4.7.0 Rate limit'], BackupDestinationFailure::MailRejected];
    }

    /**
     * @param array<string, string> $repliesByCommand
     */
    #[DataProvider('smtpRefusalProvider')]
    #[Group('slow')]
    public function testOnlyARefusalOfTheRecipientCommandIsClassifiedAsARejectedRecipient(array $repliesByCommand, BackupDestinationFailure $expectedFailure): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0, repliesByCommand: $repliesByCommand);

        $sendFailure = $this->runFailedSendWithin(2.0, $mailerTransport);

        $this->assertSame($expectedFailure, (new BackupDestinationFailureClassifier())->classify($sendFailure));
    }

    /**
     * @param array<string, string> $repliesByCommand
     */
    private function createTransportToSlowServer(float $secondsBeforeEachReply, float $secondsBetweenReplyLines = 0.0, float $secondsBetweenReplyBytes = 0.0, array $repliesByCommand = []): EsmtpTransport
    {
        $slowServerPort = $this->startSlowSmtpServer($secondsBeforeEachReply, $secondsBetweenReplyLines, $secondsBetweenReplyBytes, $repliesByCommand);

        return $this->createTransportFromDsn('smtp://127.0.0.1:' . $slowServerPort);
    }

    private function createTransportFromDsn(string $dsn): EsmtpTransport
    {
        $mailerTransportFactory = static::getContainer()->get('mailer.transport_factory');
        $this->assertInstanceOf(Transport::class, $mailerTransportFactory);

        $createdTransport = $mailerTransportFactory->fromString($dsn);
        $this->assertInstanceOf(EsmtpTransport::class, $createdTransport);

        return $createdTransport;
    }

    private function getSmtpSendDeadline(): SmtpSendDeadline
    {
        $smtpSendDeadline = static::getContainer()->get(SmtpSendDeadline::class);
        $this->assertInstanceOf(SmtpSendDeadline::class, $smtpSendDeadline);

        return $smtpSendDeadline;
    }

    private function createEmail(): Email
    {
        return (new Email())
            ->from('geoloc@example.com')
            ->to('ops@example.com')
            ->subject('Backup')
            ->text('Body');
    }

    private function sendWithin(float $allowedSeconds, EsmtpTransport $mailerTransport): ?SentMessage
    {
        return $this->getSmtpSendDeadline()->runWithin($allowedSeconds, function () use ($mailerTransport): ?SentMessage {
            try {
                return $mailerTransport->send($this->createEmail());
            } finally {
                $mailerTransport->stop();
            }
        });
    }

    private function runFailedSendWithin(float $allowedSeconds, EsmtpTransport $mailerTransport): TransportException
    {
        try {
            $this->sendWithin($allowedSeconds, $mailerTransport);
        } catch (TransportException $transportException) {
            return $transportException;
        }

        $this->fail('The send must fail at the deadline.');
    }

    private function measureFailedSendWithin(float $allowedSeconds, EsmtpTransport $mailerTransport): float
    {
        $startedAtInNanoseconds = hrtime(true);
        $this->runFailedSendWithin($allowedSeconds, $mailerTransport);

        return (hrtime(true) - $startedAtInNanoseconds) / 1_000_000_000;
    }
}
