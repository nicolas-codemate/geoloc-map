<?php

declare(strict_types=1);

namespace App\Tests\Integration\Mailer;

use App\Mailer\DeadlineBoundSocketStream;
use App\Mailer\SmtpSendDeadline;
use App\Tests\Support\SlowSmtpServerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;

class DeadlineBoundSmtpSendTest extends KernelTestCase
{
    use SlowSmtpServerTrait;

    private ?Process $slowSmtpServerProcess = null;

    protected function setUp(): void
    {
        static::bootKernel();
    }

    protected function tearDown(): void
    {
        $this->slowSmtpServerProcess?->stop(0);
        $this->slowSmtpServerProcess = null;

        parent::tearDown();
    }

    public function testAnEmailIsAcceptedByAFastServerInsideTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0);

        $sentMessage = $this->getSmtpSendDeadline()->runWithin(2.0, function () use ($mailerTransport) {
            $sentMessage = $mailerTransport->send($this->createEmail());
            $mailerTransport->stop();

            return $sentMessage;
        });

        $this->assertNotNull($sentMessage);
    }

    public function testASlowServerEndsTheSendAtTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.5);

        $secondsTheSendTook = $this->measureFailedSendWithin(1.5, $mailerTransport);

        $this->assertGreaterThan(1.4, $secondsTheSendTook);
        $this->assertLessThan(2.0, $secondsTheSendTook);
    }

    public function testASlowMultiLineReplyEndsTheSendAtTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0, secondsBetweenReplyLines: 0.6);

        $secondsTheSendTook = $this->measureFailedSendWithin(0.9, $mailerTransport);

        $this->assertGreaterThan(0.8, $secondsTheSendTook);
        $this->assertLessThan(1.15, $secondsTheSendTook);
    }

    public function testAReplySentOneByteAtATimeEndsTheSendAtTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0, secondsBetweenReplyBytes: 0.1);

        $secondsTheSendTook = $this->measureFailedSendWithin(0.8, $mailerTransport);

        $this->assertGreaterThan(0.7, $secondsTheSendTook);
        $this->assertLessThan(1.05, $secondsTheSendTook);
    }

    public function testAReplySentOneByteAtATimeIsReadWholeInsideTheDeadline(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0, secondsBetweenReplyBytes: 0.001);

        $sentMessage = $this->getSmtpSendDeadline()->runWithin(5.0, function () use ($mailerTransport) {
            $sentMessage = $mailerTransport->send($this->createEmail());
            $mailerTransport->stop();

            return $sentMessage;
        });

        $this->assertNotNull($sentMessage);
        $this->assertStringContainsString('< 250 Ok: queued as 1A2B3C', $sentMessage->getDebug());
    }

    public function testTheFailureOfTheDeadlineHoldsNoHostAndNoCode(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.5);

        $transportException = $this->runFailedSendWithin(1.0, $mailerTransport);

        $this->assertSame(0, $transportException->getCode());
        $this->assertStringNotContainsString('127.0.0.1', $transportException->getMessage());
        $this->assertStringNotContainsString('localhost', $transportException->getMessage());
    }

    public function testTheFailureOfTheDeadlineBeforeTheConnectionHoldsNoHost(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.0);

        $transportException = $this->runFailedSendWithin(0.0, $mailerTransport);

        $this->assertSame(0, $transportException->getCode());
        $this->assertStringNotContainsString('127.0.0.1', $transportException->getMessage());
    }

    public function testASendOutsideTheDeadlineIsNotLimited(): void
    {
        $mailerTransport = $this->createTransportToSlowServer(secondsBeforeEachReply: 0.2);

        $sentMessage = $mailerTransport->send($this->createEmail());
        $mailerTransport->stop();

        $this->assertNotNull($sentMessage);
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

    private function createTransportToSlowServer(float $secondsBeforeEachReply, float $secondsBetweenReplyLines = 0.0, float $secondsBetweenReplyBytes = 0.0): EsmtpTransport
    {
        [$this->slowSmtpServerProcess, $port] = $this->startSlowSmtpServerProcess($secondsBeforeEachReply, $secondsBetweenReplyLines, $secondsBetweenReplyBytes);

        return $this->createTransportFromDsn('smtp://127.0.0.1:' . $port);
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

    private function runFailedSendWithin(float $allowedSeconds, EsmtpTransport $mailerTransport): TransportException
    {
        try {
            $this->getSmtpSendDeadline()->runWithin($allowedSeconds, function () use ($mailerTransport): void {
                try {
                    $mailerTransport->send($this->createEmail());
                } finally {
                    $mailerTransport->stop();
                }
            });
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
