<?php

declare(strict_types=1);

namespace App\Model;

use App\Exception\BackupDestinationTimeBudgetSpentException;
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

    /**
     * @return float|null null when the run has no time limit, zero or negative once the budget is spent
     */
    public function findSecondsLeftAt(DateTimeImmutable $now): ?float
    {
        if (null === $this->deadline) {
            return null;
        }

        return (float) $this->deadline->format('U.u') - (float) $now->format('U.u');
    }

    public function isSpentAt(DateTimeImmutable $now): bool
    {
        $secondsLeft = $this->findSecondsLeftAt($now);

        return null !== $secondsLeft && $secondsLeft <= 0;
    }

    /**
     * @throws BackupDestinationTimeBudgetSpentException
     */
    public function assertLeftAt(DateTimeImmutable $now): void
    {
        if ($this->isSpentAt($now)) {
            throw new BackupDestinationTimeBudgetSpentException($this);
        }
    }
}
