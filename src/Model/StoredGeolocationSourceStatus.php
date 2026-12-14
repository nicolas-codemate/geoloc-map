<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

/**
 * What the pool keeps for one source: its status, and when it was recorded.
 */
final readonly class StoredGeolocationSourceStatus
{
    public function __construct(
        public GeolocationSourceStatus $status,
        public DateTimeImmutable $recordedAt,
    ) {
    }
}
