<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Closure;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

final class ProgrammableMailerTransport implements TransportInterface
{
    private ?Throwable $sendFailure = null;

    private ?Closure $beforeEachSend = null;

    /** @var list<Email> */
    private array $sentEmails = [];

    public function __construct(
        private readonly TransportInterface $decoratedTransport,
    ) {
    }

    public function failSendsWith(?Throwable $sendFailure): void
    {
        $this->sendFailure = $sendFailure;
    }

    /**
     * @param Closure(): void|null $beforeEachSend
     */
    public function runBeforeEachSend(?Closure $beforeEachSend): void
    {
        $this->beforeEachSend = $beforeEachSend;
    }

    /**
     * @return list<Email> the e-mails the transport accepted, in sending order
     */
    public function listSentEmails(): array
    {
        return $this->sentEmails;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (null !== $this->beforeEachSend) {
            ($this->beforeEachSend)();
        }

        if (null !== $this->sendFailure) {
            throw $this->sendFailure;
        }

        $sentMessage = $this->decoratedTransport->send($message, $envelope);
        if ($message instanceof Email) {
            $this->sentEmails[] = $message;
        }

        return $sentMessage;
    }

    public function __toString(): string
    {
        return (string) $this->decoratedTransport;
    }
}
