<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\Attributes\After;
use Symfony\Component\Process\Process;

trait SlowSmtpServerTrait
{
    private ?Process $slowSmtpServerProcess = null;

    /**
     * Starts an SMTP server that accepts any e-mail, from another process, and waits before each reply, between the lines of a multi-line reply, and between the bytes of a line.
     *
     * @param array<string, string> $repliesByCommand the reply to give instead of "250 Ok", keyed by the first four letters of the command, e.g. ['RCPT' => '550 5.1.1 No such user']
     *
     * @return int the port the server listens on
     */
    private function startSlowSmtpServer(float $secondsBeforeEachReply, float $secondsBetweenReplyLines = 0.0, float $secondsBetweenReplyBytes = 0.0, array $repliesByCommand = []): int
    {
        $slowSmtpServerCode = <<<'PHP'
            $secondsBeforeEachReply = (float) $argv[1];
            $secondsBetweenReplyLines = (float) $argv[2];
            $secondsBetweenReplyBytes = (float) $argv[3];
            $repliesByCommand = json_decode($argv[4], true);
            $server = stream_socket_server('tcp://127.0.0.1:0');
            $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
            echo "listening $port\n";
            $pause = static function (float $seconds): void {
                if ($seconds > 0) {
                    usleep((int) ($seconds * 1000000));
                }
            };
            $reply = static function ($connection, array $lines) use ($pause, $secondsBeforeEachReply, $secondsBetweenReplyLines, $secondsBetweenReplyBytes): void {
                $pause($secondsBeforeEachReply);
                foreach ($lines as $index => $line) {
                    if ($index > 0) {
                        $pause($secondsBetweenReplyLines);
                    }
                    if ($secondsBetweenReplyBytes <= 0) {
                        @fwrite($connection, $line . "\r\n");
                        continue;
                    }
                    foreach (str_split($line . "\r\n") as $byteIndex => $byte) {
                        if ($byteIndex > 0) {
                            $pause($secondsBetweenReplyBytes);
                        }
                        @fwrite($connection, $byte);
                    }
                }
            };
            while (false !== ($connection = @stream_socket_accept($server, 120))) {
                $reply($connection, ['220 slow.test ESMTP']);
                $isReadingMessage = false;
                while (false !== ($line = fgets($connection))) {
                    if ($isReadingMessage) {
                        if ('.' === rtrim($line)) {
                            $isReadingMessage = false;
                            $reply($connection, ['250 Ok: queued as 1A2B3C']);
                        }
                        continue;
                    }
                    $command = strtoupper(substr($line, 0, 4));
                    if ('QUIT' === $command) {
                        $reply($connection, ['221 Bye']);
                        break;
                    }
                    if ('DATA' === $command) {
                        $isReadingMessage = true;
                        $reply($connection, ['354 End data with <CR><LF>.<CR><LF>']);
                        continue;
                    }
                    if ('EHLO' === $command) {
                        $reply($connection, ['250-slow.test', '250-SIZE 10485760', '250 8BITMIME']);
                        continue;
                    }
                    if (array_key_exists($command, $repliesByCommand)) {
                        $reply($connection, [$repliesByCommand[$command]]);
                        continue;
                    }
                    $reply($connection, ['250 Ok']);
                }
                fclose($connection);
            }
            PHP;

        $slowSmtpServerProcess = new Process(
            ['php', '-r', $slowSmtpServerCode, '--', (string) $secondsBeforeEachReply, (string) $secondsBetweenReplyLines, (string) $secondsBetweenReplyBytes, json_encode((object) $repliesByCommand, JSON_THROW_ON_ERROR)],
            dirname(__DIR__, 2),
        );
        $slowSmtpServerProcess->start();
        $this->slowSmtpServerProcess = $slowSmtpServerProcess;
        $slowSmtpServerProcess->waitUntil(static fn (string $outputType, string $output): bool => str_contains($output, 'listening'));
        $this->assertTrue($slowSmtpServerProcess->isRunning(), $slowSmtpServerProcess->getErrorOutput());
        $this->assertSame(1, preg_match('/listening (\d+)/', $slowSmtpServerProcess->getOutput(), $portMatches));

        return (int) $portMatches[1];
    }

    #[After(priority: 10)]
    protected function stopSlowSmtpServer(): void
    {
        $this->slowSmtpServerProcess?->stop(0);
        $this->slowSmtpServerProcess = null;
    }
}
