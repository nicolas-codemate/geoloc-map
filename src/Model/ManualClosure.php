<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;
use DateTimeZone;

final readonly class ManualClosure
{
    public DateTimeImmutable $startedAt;

    public ?DateTimeImmutable $reopensAt;

    public function __construct(DateTimeImmutable $startedAt, ?DateTimeImmutable $reopensAt)
    {
        // The hours shown and the time rules are wall times of the default zone, while the database gives UTC instants.
        $defaultTimeZone = new DateTimeZone(date_default_timezone_get());
        $this->startedAt = $startedAt->setTimezone($defaultTimeZone);
        $this->reopensAt = $reopensAt?->setTimezone($defaultTimeZone);
    }

    public function isActiveAt(DateTimeImmutable $instant): bool
    {
        return null === $this->reopensAt || $instant < $this->reopensAt;
    }
}
