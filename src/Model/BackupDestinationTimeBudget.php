<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final readonly class BackupDestinationTimeBudget
{
    /**
     * @param int|null $seconds null when the run has no time limit
     * @param DateTimeImmutable|null $deadline null when the run has no time limit
     */
    private function __construct(
        public ?int $seconds,
        public ?DateTimeImmutable $deadline,
    ) {
    }

    public static function startingAt(DateTimeImmutable $startedAt, int $seconds): self
    {
        return new self($seconds, $startedAt->modify(sprintf('+%d seconds', $seconds)));
    }

    public static function unlimited(): self
    {
        return new self(null, null);
    }

    public function isSpentAt(DateTimeImmutable $now): bool
    {
        return null !== $this->deadline && $now >= $this->deadline;
    }
}
