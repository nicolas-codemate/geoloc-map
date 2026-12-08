<?php

declare(strict_types=1);

namespace App\Mailer;

use Closure;
use DateTimeImmutable;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * Symfony Mailer only has a "timeout" DSN option, which applies to each wait of the SMTP dialogue, never to the whole send:
 * a server that answers slowly at every step keeps the send going for as long as it likes.
 * This stream wraps the SocketStream built from the DSN and, before every wait, lowers its timeout to the time left in SmtpSendDeadline.
 */
final class DeadlineBoundSocketStream extends AbstractStream
{
    private const int MAXIMUM_BYTES_PER_WRITE = 8192;

    private bool $nextWaitIsLimitedByTheDeadline = false;

    private string $dialogueDebug = '';

    public function __construct(
        private readonly SocketStream $socketStream,
        private readonly SmtpSendDeadline $smtpSendDeadline,
    ) {
    }

    public function disableTls(): static
    {
        $this->socketStream->disableTls();

        return $this;
    }

    public function isTLS(): bool
    {
        return $this->socketStream->isTLS();
    }

    public function setHost(string $host): static
    {
        $this->socketStream->setHost($host);

        return $this;
    }

    public function getHost(): string
    {
        return $this->socketStream->getHost();
    }

    public function setPort(int $port): static
    {
        $this->socketStream->setPort($port);

        return $this;
    }

    public function getPort(): int
    {
        return $this->socketStream->getPort();
    }

    public function initialize(): void
    {
        $configuredTimeout = $this->socketStream->getTimeout();
        $this->socketStream->setTimeout($this->computeWaitTimeoutWithinTheDeadline());

        try {
            $this->runWithDeadlineFailureWhenTimeIsOver(fn () => $this->socketStream->initialize());
        } finally {
            $this->socketStream->setTimeout($configuredTimeout);
        }

        // SocketStream is final and has no getter for its resource: the protected property is shared through AbstractStream.
        $this->stream = $this->socketStream->stream;
        $this->in = &$this->stream;
        $this->out = &$this->stream;
    }

    /**
     * fgets() reads until the end of the line and gives each read of the socket its own timeout: a server that sends one byte at a time keeps it going.
     * This loop reads the bytes already received, or one more byte, at each turn, so that every wait is limited to the time left.
     */
    public function readLine(): string
    {
        $readStream = $this->out;
        if (!is_resource($readStream)) {
            throw new TransportException('The SMTP connection is not open.');
        }

        if (feof($readStream)) {
            return '';
        }

        $line = $this->runWithDeadlineFailureWhenTimeIsOver(function () use ($readStream): string {
            $line = '';
            while (!str_ends_with($line, "\n")) {
                $receivedByteCount = stream_get_meta_data($readStream)['unread_bytes'];
                if (0 === $receivedByteCount) {
                    $this->limitNextWaitToTheTimeLeft();
                }

                $lineStart = @fgets($readStream, max(1, $receivedByteCount) + 1);
                if (false !== $lineStart && '' !== $lineStart) {
                    $line .= $lineStart;

                    continue;
                }

                if ('' !== $line && feof($readStream)) {
                    break;
                }

                throw $this->buildReadFailureException($readStream);
            }

            return $line;
        });

        $this->dialogueDebug .= sprintf('[%s] < %s', $this->formatDebugTimestamp(), $line);

        return $line;
    }

    public function write(string $bytes, bool $debug = true): void
    {
        if ($debug) {
            $debugTimestamp = $this->formatDebugTimestamp();
            foreach (explode("\n", trim($bytes)) as $writtenLine) {
                $this->dialogueDebug .= sprintf("[%s] > %s\n", $debugTimestamp, $writtenLine);
            }
        }

        $byteCount = strlen($bytes);
        for ($sliceOffset = 0; $sliceOffset < $byteCount; $sliceOffset += self::MAXIMUM_BYTES_PER_WRITE) {
            $this->limitNextWaitToTheTimeLeft();

            $slice = substr($bytes, $sliceOffset, self::MAXIMUM_BYTES_PER_WRITE);
            $this->runWithDeadlineFailureWhenTimeIsOver(fn () => parent::write($slice, false));
        }
    }

    /**
     * The dialogue that AbstractStream keeps in a private property: readLine() no longer goes through AbstractStream, so this stream keeps it.
     */
    public function getDebug(): string
    {
        $dialogueDebug = $this->dialogueDebug;
        $this->dialogueDebug = '';

        return $dialogueDebug;
    }

    public function startTLS(): bool
    {
        $this->limitNextWaitToTheTimeLeft();

        return $this->runWithDeadlineFailureWhenTimeIsOver(fn (): bool => $this->socketStream->startTLS());
    }

    public function terminate(): void
    {
        $this->socketStream->terminate();

        parent::terminate();
    }

    protected function getReadConnectionDescription(): string
    {
        return $this->socketStream->getHost() . ':' . $this->socketStream->getPort();
    }

    private function limitNextWaitToTheTimeLeft(): void
    {
        if (!is_resource($this->stream)) {
            throw new TransportException('The SMTP connection is not open.');
        }

        $waitTimeout = $this->computeWaitTimeoutWithinTheDeadline();
        $this->nextWaitIsLimitedByTheDeadline = $waitTimeout < $this->socketStream->getTimeout();

        $wholeSeconds = (int) $waitTimeout;
        $microseconds = max(1, (int) (($waitTimeout - $wholeSeconds) * 1_000_000));
        stream_set_timeout($this->stream, $wholeSeconds, $microseconds);
    }

    /**
     * @throws TransportException when the deadline has passed
     */
    private function computeWaitTimeoutWithinTheDeadline(): float
    {
        $configuredTimeout = $this->socketStream->getTimeout();
        $secondsLeft = $this->smtpSendDeadline->findSecondsLeft();
        if (null === $secondsLeft) {
            return $configuredTimeout;
        }

        if ($secondsLeft <= 0) {
            throw $this->buildDeadlineReachedException();
        }

        return min($configuredTimeout, $secondsLeft);
    }

    /**
     * @template TResult
     *
     * @param Closure(): TResult $socketOperation
     *
     * @return TResult
     */
    private function runWithDeadlineFailureWhenTimeIsOver(Closure $socketOperation): mixed
    {
        try {
            return $socketOperation();
        } catch (TransportException $transportException) {
            throw $this->replaceByDeadlineExceptionWhenTimeIsOver($transportException);
        }
    }

    private function replaceByDeadlineExceptionWhenTimeIsOver(TransportException $transportException): TransportException
    {
        $secondsLeft = $this->smtpSendDeadline->findSecondsLeft();
        $deadlinePassed = null !== $secondsLeft && $secondsLeft <= 0;
        $waitTimedOutOnTheDeadline = $this->nextWaitIsLimitedByTheDeadline
            && is_resource($this->stream)
            && stream_get_meta_data($this->stream)['timed_out'];

        if ($deadlinePassed || $waitTimedOutOnTheDeadline) {
            return $this->buildDeadlineReachedException();
        }

        return $transportException;
    }

    /**
     * The messages of AbstractStream::readLine().
     *
     * @param resource $readStream
     */
    private function buildReadFailureException($readStream): TransportException
    {
        $connectionDescription = $this->getReadConnectionDescription();
        if (stream_get_meta_data($readStream)['timed_out']) {
            return new TransportException(sprintf('Connection to "%s" timed out.', $connectionDescription));
        }

        if (feof($readStream)) {
            return new TransportException(sprintf('Connection to "%s" has been closed unexpectedly.', $connectionDescription));
        }

        return new TransportException(sprintf('Unable to read from connection to "%s": %s', $connectionDescription, error_get_last()['message'] ?? ''));
    }

    private function formatDebugTimestamp(): string
    {
        return (new DateTimeImmutable())->format('Y-m-d\\TH:i:s.up');
    }

    private function buildDeadlineReachedException(): TransportException
    {
        return new TransportException('The SMTP send did not end within its time limit.');
    }
}
