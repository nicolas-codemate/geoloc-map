<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationFailure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

final readonly class BackupDestinationStatus
{
    private const string DISPLAYED_DATE_FORMAT = 'd/m/Y H:i:s';

    /**
     * @param DateTimeImmutable|null $lastFailedAt null when $lastFailure is null, set otherwise
     * @param array<string, EmailRecipientDeliveryStatus> $emailRecipientStatuses keyed by recipient address; empty for any other destination and before the first send
     */
    public function __construct(
        public ?DateTimeImmutable $lastAttemptedAt,
        public ?DateTimeImmutable $lastSucceededAt,
        public ?DateTimeImmutable $lastFailedAt,
        public ?BackupDestinationFailure $lastFailure,
        public array $emailRecipientStatuses = [],
    ) {
        $hasLastFailedAt = null !== $lastFailedAt;
        $hasLastFailure = null !== $lastFailure;
        if ($hasLastFailedAt !== $hasLastFailure) {
            throw new InvalidArgumentException('A backup destination failure has both a date and a cause, or neither.');
        }

        $hasResultDate = null !== $lastSucceededAt || $hasLastFailedAt;
        if ($hasResultDate && null === $lastAttemptedAt) {
            throw new InvalidArgumentException('A backup destination with a success or a failure has a last attempt date.');
        }
    }

    public static function neverAttempted(): self
    {
        return new self(null, null, null, null);
    }

    public function withSuccess(DateTimeImmutable $succeededAt): self
    {
        return new self($succeededAt, $succeededAt, $this->lastFailedAt, $this->lastFailure, $this->emailRecipientStatuses);
    }

    public function withFailure(DateTimeImmutable $failedAt, BackupDestinationFailure $failure): self
    {
        return new self($failedAt, $this->lastSucceededAt, $failedAt, $failure, $this->emailRecipientStatuses);
    }

    /**
     * The time budget stopped the attempt before a result: only the attempt date moves, so this destination runs after the others next time.
     */
    public function withInterruptedAttempt(DateTimeImmutable $attemptedAt): self
    {
        return new self($attemptedAt, $this->lastSucceededAt, $this->lastFailedAt, $this->lastFailure, $this->emailRecipientStatuses);
    }

    /**
     * Only the recipient moves: the result of the attempt is saved once the whole attempt has ended.
     */
    public function withRecipientStatus(string $recipientAddress, EmailRecipientDeliveryStatus $recipientStatus): self
    {
        $emailRecipientStatuses = [...$this->emailRecipientStatuses, $recipientAddress => $recipientStatus];

        return new self($this->lastAttemptedAt, $this->lastSucceededAt, $this->lastFailedAt, $this->lastFailure, $emailRecipientStatuses);
    }

    public function findRecipientStatus(string $recipientAddress): ?EmailRecipientDeliveryStatus
    {
        return $this->emailRecipientStatuses[$recipientAddress] ?? null;
    }

    /**
     * @return list<string> sorted
     */
    public function listRefusedRecipientAddresses(): array
    {
        $refusedRecipientAddresses = [];
        foreach ($this->emailRecipientStatuses as $recipientAddress => $recipientStatus) {
            if ($recipientStatus->isRefused()) {
                $refusedRecipientAddresses[] = $recipientAddress;
            }
        }

        sort($refusedRecipientAddresses);

        return $refusedRecipientAddresses;
    }

    /**
     * The status of this e-mail destination for a new list of recipients: dates restart at "never", the recipients still configured keep their own status.
     * A new address inherits the send bound of the removed refused recipient that is the furthest behind, so it receives what that recipient missed;
     * with no removed refused recipient, it starts with the newest snapshot only.
     * An entry written before the recipients were sent one e-mail each cannot tell which recipient was refused: after such a failure, every removed recipient counts as refused.
     *
     * @param list<string> $configuredRecipientAddresses
     */
    public function carriedOverToRecipients(array $configuredRecipientAddresses): self
    {
        $lastAttemptMayHaveRefusedARecipient = $this->hasFailedSinceLastSuccess() && true === $this->lastFailure?->mayComeFromARefusedEmailRecipient();

        $removedRefusedStatus = null;
        foreach ($this->emailRecipientStatuses as $recipientAddress => $recipientStatus) {
            $isRemoved = !in_array($recipientAddress, $configuredRecipientAddresses, true);
            $countsAsRefused = $recipientStatus->isRefused() || $lastAttemptMayHaveRefusedARecipient;
            if (!$isRemoved || !$countsAsRefused) {
                continue;
            }

            if (null === $removedRefusedStatus || $recipientStatus->startsBefore($removedRefusedStatus)) {
                $removedRefusedStatus = $recipientStatus;
            }
        }

        $statusOfNewRecipient = $removedRefusedStatus?->withoutRefusal() ?? EmailRecipientDeliveryStatus::neverSent();

        $carriedOverStatuses = [];
        foreach ($configuredRecipientAddresses as $configuredRecipientAddress) {
            $carriedOverStatuses[$configuredRecipientAddress] = $this->emailRecipientStatuses[$configuredRecipientAddress] ?? $statusOfNewRecipient;
        }

        return new self(null, null, null, null, $carriedOverStatuses);
    }

    public function hasFailedSinceLastSuccess(): bool
    {
        if (null === $this->lastFailedAt) {
            return false;
        }

        if (null === $this->lastSucceededAt) {
            return true;
        }

        return $this->lastFailedAt > $this->lastSucceededAt;
    }

    public function formatLastSucceededAt(DateTimeZone $timeZone): string
    {
        $lastSucceededAt = $this->lastSucceededAt ?? throw new LogicException('A backup destination that never received a snapshot has no success date.');

        return $lastSucceededAt->setTimezone($timeZone)->format(self::DISPLAYED_DATE_FORMAT);
    }

    public function formatLastFailedAt(DateTimeZone $timeZone): string
    {
        $lastFailedAt = $this->lastFailedAt ?? throw new LogicException('A backup destination that never failed has no failure date.');

        return $lastFailedAt->setTimezone($timeZone)->format(self::DISPLAYED_DATE_FORMAT);
    }

    /**
     * @param non-empty-list<string> $refusedRecipientAddresses
     */
    public static function describeRefusedRecipientAddressesInFrench(array $refusedRecipientAddresses): string
    {
        $refusedRecipientsSentence = 1 === count($refusedRecipientAddresses)
            ? 'Destinataire refusé par le serveur d\'envoi : %s.'
            : 'Destinataires refusés par le serveur d\'envoi : %s.';

        return sprintf($refusedRecipientsSentence, implode(', ', $refusedRecipientAddresses));
    }

    public function describeRefusedRecipientsInFrench(): string
    {
        $refusedRecipientAddresses = $this->listRefusedRecipientAddresses();
        if ([] === $refusedRecipientAddresses) {
            throw new LogicException('A backup destination with no refused recipient has no refused recipient to describe.');
        }

        return self::describeRefusedRecipientAddressesInFrench($refusedRecipientAddresses);
    }
}
