<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final readonly class BackupDestinationTimeBudget
{
    private function __construct(
        public int $seconds,
        public DateTimeImmutable $deadline,
    ) {
    }

    public static function startingAt(DateTimeImmutable $startedAt, int $seconds): self
    {
        return new self($seconds, $startedAt->modify(sprintf('+%d seconds', $seconds)));
    }

    public function isSpentAt(DateTimeImmutable $now): bool
    {
        return $now >= $this->deadline;
    }
}
