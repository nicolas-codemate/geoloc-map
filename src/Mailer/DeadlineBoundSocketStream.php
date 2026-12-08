<?php

declare(strict_types=1);

namespace App\Mailer;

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
        $secondsLeft = $this->smtpSendDeadline->findSecondsLeft();
        if (null !== $secondsLeft && $secondsLeft <= 0) {
            throw $this->buildDeadlineReachedException();
        }

        $connectTimeout = null === $secondsLeft ? $configuredTimeout : min($configuredTimeout, $secondsLeft);
        $this->socketStream->setTimeout($connectTimeout);

        try {
            $this->socketStream->initialize();
        } catch (TransportException $transportException) {
            throw $this->replaceByDeadlineExceptionWhenTimeIsOver($transportException);
        } finally {
            $this->socketStream->setTimeout($configuredTimeout);
        }

        // SocketStream is final and has no getter for its resource: the protected property is shared through AbstractStream.
        $this->stream = $this->socketStream->stream;
        $this->in = &$this->stream;
        $this->out = &$this->stream;
    }

    public function readLine(): string
    {
        $this->limitNextWaitToTheTimeLeft();

        try {
            return parent::readLine();
        } catch (TransportException $transportException) {
            throw $this->replaceByDeadlineExceptionWhenTimeIsOver($transportException);
        }
    }

    public function write(string $bytes, bool $debug = true): void
    {
        foreach (str_split($bytes, self::MAXIMUM_BYTES_PER_WRITE) as $slice) {
            $this->limitNextWaitToTheTimeLeft();

            try {
                parent::write($slice, $debug);
            } catch (TransportException $transportException) {
                throw $this->replaceByDeadlineExceptionWhenTimeIsOver($transportException);
            }
        }
    }

    public function startTLS(): bool
    {
        $this->limitNextWaitToTheTimeLeft();

        try {
            return $this->socketStream->startTLS();
        } catch (TransportException $transportException) {
            throw $this->replaceByDeadlineExceptionWhenTimeIsOver($transportException);
        }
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

        $waitTimeout = $this->socketStream->getTimeout();
        $secondsLeft = $this->smtpSendDeadline->findSecondsLeft();
        $this->nextWaitIsLimitedByTheDeadline = null !== $secondsLeft && $secondsLeft < $waitTimeout;

        if (null !== $secondsLeft) {
            if ($secondsLeft <= 0) {
                throw $this->buildDeadlineReachedException();
            }

            $waitTimeout = min($waitTimeout, $secondsLeft);
        }

        $wholeSeconds = (int) $waitTimeout;
        $microseconds = max(1, (int) (($waitTimeout - $wholeSeconds) * 1_000_000));
        stream_set_timeout($this->stream, $wholeSeconds, $microseconds);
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

    private function buildDeadlineReachedException(): TransportException
    {
        return new TransportException('The SMTP send did not end within its time limit.');
    }
}
