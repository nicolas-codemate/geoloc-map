<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final readonly class ManualClosure
{
    public function __construct(
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $reopensAt,
    ) {
    }

    public function isActiveAt(DateTimeImmutable $instant): bool
    {
        return null === $this->reopensAt || $instant < $this->reopensAt;
    }
}
