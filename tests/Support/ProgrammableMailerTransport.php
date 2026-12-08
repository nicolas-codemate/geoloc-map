<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Closure;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

final class ProgrammableMailerTransport implements TransportInterface
{
    private ?Throwable $sendFailure = null;

    private ?Closure $beforeEachSend = null;

    /** @var array<string, Throwable> keyed by recipient address */
    private array $refusalsByRecipientAddress = [];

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

    public function refuseRecipient(string $recipientAddress, Throwable $refusal): void
    {
        $this->refusalsByRecipientAddress[$recipientAddress] = $refusal;
    }

    public function acceptEveryRecipient(): void
    {
        $this->refusalsByRecipientAddress = [];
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

    /**
     * @return list<string>
     */
    public static function listRecipientAddresses(Email $email): array
    {
        return array_map(static fn (Address $recipient): string => $recipient->getAddress(), $email->getTo());
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (null !== $this->beforeEachSend) {
            ($this->beforeEachSend)();
        }

        if (null !== $this->sendFailure) {
            throw $this->sendFailure;
        }

        if ($message instanceof Email) {
            foreach ($message->getTo() as $recipient) {
                $refusal = $this->refusalsByRecipientAddress[$recipient->getAddress()] ?? null;
                if (null !== $refusal) {
                    throw $refusal;
                }
            }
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
