<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

/**
 * What the pool keeps for one object: its status, and when the administration last cleared it.
 */
final readonly class StoredGeolocationSourceStatus
{
    /**
     * @param GeolocationSourceStatus|null $status null once cleared, until a source read after the clearing answers
     * @param DateTimeImmutable|null $clearedAt null when the administration never cleared the status
     */
    public function __construct(
        public ?GeolocationSourceStatus $status,
        public ?DateTimeImmutable $clearedAt,
    ) {
    }

    public function isClearedAfter(DateTimeImmutable $definitionReadAt): bool
    {
        return null !== $this->clearedAt && $definitionReadAt < $this->clearedAt;
    }
}
