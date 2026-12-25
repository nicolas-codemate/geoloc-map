<?php

declare(strict_types=1);

namespace App\Tests\Integration\Mailer;

use App\Mailer\DeadlineBoundSocketStream;
use App\Mailer\SmtpSendDeadline;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Process\Process;

class DeadlineBoundSocketStreamTest extends TestCase
{
    private ?Process $scriptedServerProcess = null;

    private SmtpSendDeadline $smtpSendDeadline;

    protected function setUp(): void
    {
        $this->smtpSendDeadline = new SmtpSendDeadline();
    }

    protected function tearDown(): void
    {
        $this->scriptedServerProcess?->stop(0);
        $this->scriptedServerProcess = null;

        parent::tearDown();
    }

    public function testReadingBeforeTheConnectionIsOpenIsRefused(): void
    {
        $deadlineBoundStream = new DeadlineBoundSocketStream(new SocketStream(), $this->smtpSendDeadline);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The SMTP connection is not open.');

        $deadlineBoundStream->readLine();
    }

    public function testWritingBeforeTheConnectionIsOpenIsRefused(): void
    {
        $deadlineBoundStream = new DeadlineBoundSocketStream(new SocketStream(), $this->smtpSendDeadline);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The SMTP connection is not open.');

        $deadlineBoundStream->write("EHLO example.org\r\n");
    }

    #[Group('slow')]
    public function testReadingAConnectionClosedByTheServerAfterItsLastLineReturnsAnEmptyLine(): void
    {
        $deadlineBoundStream = $this->openStreamToScriptedServer('fwrite($connection, "220 ready\r\n"); fclose($connection);');

        $this->assertSame("220 ready\r\n", $deadlineBoundStream->readLine());
        $this->waitForTheServerToEnd();
        $this->assertSame('', $deadlineBoundStream->readLine());
    }

    #[Group('slow')]
    public function testALastLineWithoutLineEndBeforeTheServerClosesIsReturnedAsItIs(): void
    {
        $deadlineBoundStream = $this->openStreamToScriptedServer('fwrite($connection, "220 partial"); usleep(200000); fclose($connection);');

        $this->assertSame('220 partial', $deadlineBoundStream->readLine());
    }

    #[Group('slow')]
    public function testAConnectionClosedWhileWaitingForAReplyKeepsItsOwnFailureInsideTheDeadline(): void
    {
        $deadlineBoundStream = $this->openStreamToScriptedServer('usleep(300000); fclose($connection);');

        $transportException = $this->smtpSendDeadline->runWithin(5.0, static function () use ($deadlineBoundStream): TransportException {
            try {
                $deadlineBoundStream->readLine();
            } catch (TransportException $transportException) {
                return $transportException;
            }

            self::fail('Reading a closed connection must fail.');
        });

        $this->assertMatchesRegularExpression('/^Connection to "127\.0\.0\.1:\d+" has been closed unexpectedly\.$/', $transportException->getMessage());
    }

    #[Group('slow')]
    public function testAFailedTlsHandshakeKeepsTheFailureOfTheSocketStream(): void
    {
        $deadlineBoundStream = $this->openStreamToScriptedServer('fread($connection, 1024); fwrite($connection, "this is not TLS\r\n"); usleep(500000); fclose($connection);');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to connect with STARTTLS');

        $this->smtpSendDeadline->runWithin(5.0, static fn (): bool => $deadlineBoundStream->startTLS());
    }

    /**
     * The server accepts one connection, runs $connectionScript on it with the variable $connection, then ends.
     */
    private function openStreamToScriptedServer(string $connectionScript): DeadlineBoundSocketStream
    {
        $scriptedServerCode = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
            echo "listening $port\n";
            $connection = stream_socket_accept($server, 30);
            PHP;

        $scriptedServerProcess = new Process(['php', '-r', $scriptedServerCode . "\n" . $connectionScript]);
        $scriptedServerProcess->start();
        $this->scriptedServerProcess = $scriptedServerProcess;
        $scriptedServerProcess->waitUntil(static fn (string $outputType, string $output): bool => str_contains($output, 'listening'));
        $this->assertSame(1, preg_match('/listening (\d+)/', $scriptedServerProcess->getOutput(), $portMatches), $scriptedServerProcess->getErrorOutput());

        $socketStream = new SocketStream();
        $socketStream->setHost('127.0.0.1');
        $socketStream->setPort((int) $portMatches[1]);
        $socketStream->disableTls();

        $deadlineBoundStream = new DeadlineBoundSocketStream($socketStream, $this->smtpSendDeadline);
        $deadlineBoundStream->initialize();

        return $deadlineBoundStream;
    }

    private function waitForTheServerToEnd(): void
    {
        $this->scriptedServerProcess?->wait();
    }
}
