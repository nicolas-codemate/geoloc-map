<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * What one recipient of an e-mail destination received: the next run sends it the snapshots after $lastSentBackupId, or from $firstMissedBackupId.
 */
final readonly class EmailRecipientDeliveryStatus
{
    /**
     * @param string|null $lastSentBackupId the newest snapshot this recipient received, null before the first delivery
     * @param string|null $firstMissedBackupId the first snapshot refused to a recipient that never received one, null otherwise
     * @param DateTimeImmutable|null $lastRefusedAt the last refusal by the sending server, null once a snapshot was delivered since
     */
    public function __construct(
        public ?string $lastSentBackupId,
        public ?string $firstMissedBackupId,
        public ?DateTimeImmutable $lastRefusedAt,
    ) {
        if (null !== $lastSentBackupId && null !== $firstMissedBackupId) {
            throw new InvalidArgumentException('A recipient that received a snapshot has no first missed snapshot.');
        }
    }

    public static function neverSent(): self
    {
        return new self(null, null, null);
    }

    public function withDeliveredBackup(string $backupId): self
    {
        return new self($backupId, null, null);
    }

    public function withRefusal(DateTimeImmutable $refusedAt, string $refusedBackupId): self
    {
        $neverReceivedAnything = null === $this->lastSentBackupId && null === $this->firstMissedBackupId;
        $firstMissedBackupId = $neverReceivedAnything ? $refusedBackupId : $this->firstMissedBackupId;

        return new self($this->lastSentBackupId, $firstMissedBackupId, $refusedAt);
    }

    public function withoutRefusal(): self
    {
        return new self($this->lastSentBackupId, $this->firstMissedBackupId, null);
    }

    public function isRefused(): bool
    {
        return null !== $this->lastRefusedAt;
    }

    /**
     * A recipient with no send bound receives the newest snapshot only.
     */
    public function isDueBackup(string $backupId, string $newestBackupId): bool
    {
        $startKey = $this->computeStartKey();
        if (null === $startKey) {
            return $backupId === $newestBackupId;
        }

        // The id starts with a fixed-width UTC timestamp, so the id order is the creation order.
        return strcmp($backupId, $startKey) >= 0;
    }

    /**
     * True when the snapshots this recipient is due start earlier than the other recipient's. A recipient with no send bound starts last.
     */
    public function startsBefore(self $other): bool
    {
        return $this->compareStart($other) < 0;
    }

    /**
     * Negative when the snapshots this recipient is due start earlier than the other recipient's, positive when later, zero when at the same snapshot.
     * A recipient with no send bound starts last.
     */
    public function compareStart(self $other): int
    {
        $ownStartKey = $this->computeStartKey();
        $otherStartKey = $other->computeStartKey();

        if (null === $ownStartKey && null === $otherStartKey) {
            return 0;
        }

        if (null === $ownStartKey) {
            return 1;
        }

        if (null === $otherStartKey) {
            return -1;
        }

        return strcmp($ownStartKey, $otherStartKey);
    }

    /**
     * The smallest id this recipient is due: the first missed one, or the lowest id after the last sent one (the id followed by a NUL byte).
     */
    private function computeStartKey(): ?string
    {
        if (null !== $this->firstMissedBackupId) {
            return $this->firstMissedBackupId;
        }

        if (null !== $this->lastSentBackupId) {
            return $this->lastSentBackupId . "\0";
        }

        return null;
    }
}
