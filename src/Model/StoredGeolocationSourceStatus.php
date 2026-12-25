<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

/**
 * What the pool keeps for one source: its status, and when it was recorded.
 */
final readonly class StoredGeolocationSourceStatus
{
    public const int REWRITE_INTERVAL_IN_SECONDS = 60;

    public function __construct(
        public GeolocationSourceStatus $status,
        public DateTimeImmutable $recordedAt,
    ) {
    }

    // The administration shows ages by whole minutes, and a rewrite at least once a minute keeps the 7-day expiry of a long failure.
    public function isRecordedLessThanARewriteIntervalBefore(DateTimeImmutable $now): bool
    {
        return $now->getTimestamp() - $this->recordedAt->getTimestamp() < self::REWRITE_INTERVAL_IN_SECONDS;
    }
}
