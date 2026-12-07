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
     * @param string|null $lastSentBackupId the newest snapshot an e-mail destination sent, null for any other destination and before the first send
     */
    public function __construct(
        public ?DateTimeImmutable $lastAttemptedAt,
        public ?DateTimeImmutable $lastSucceededAt,
        public ?DateTimeImmutable $lastFailedAt,
        public ?BackupDestinationFailure $lastFailure,
        public ?string $lastSentBackupId = null,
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
        return new self($succeededAt, $succeededAt, $this->lastFailedAt, $this->lastFailure, $this->lastSentBackupId);
    }

    public function withFailure(DateTimeImmutable $failedAt, BackupDestinationFailure $failure): self
    {
        return new self($failedAt, $this->lastSucceededAt, $failedAt, $failure, $this->lastSentBackupId);
    }

    /**
     * The time budget stopped the attempt before a result: only the attempt date moves, so this destination runs after the others next time.
     */
    public function withInterruptedAttempt(DateTimeImmutable $attemptedAt): self
    {
        return new self($attemptedAt, $this->lastSucceededAt, $this->lastFailedAt, $this->lastFailure, $this->lastSentBackupId);
    }

    /**
     * Only the watermark moves: the result of the attempt is saved once the whole attempt has ended.
     */
    public function withSentBackup(string $backupId): self
    {
        return new self($this->lastAttemptedAt, $this->lastSucceededAt, $this->lastFailedAt, $this->lastFailure, $backupId);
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
}
