<?php

declare(strict_types=1);

namespace App\Mailer;

use Closure;

final class SmtpSendDeadline
{
    private ?int $deadlineInNanoseconds = null;

    /**
     * @template TResult
     *
     * @param Closure(): TResult $send
     *
     * @return TResult
     */
    public function runWithin(float $allowedSeconds, Closure $send): mixed
    {
        $previousDeadlineInNanoseconds = $this->deadlineInNanoseconds;
        $this->deadlineInNanoseconds = hrtime(true) + (int) ($allowedSeconds * 1_000_000_000);

        try {
            return $send();
        } finally {
            $this->deadlineInNanoseconds = $previousDeadlineInNanoseconds;
        }
    }

    /**
     * @return float|null null outside runWithin(), zero or negative once the deadline has passed
     */
    public function findSecondsLeft(): ?float
    {
        if (null === $this->deadlineInNanoseconds) {
            return null;
        }

        return ($this->deadlineInNanoseconds - hrtime(true)) / 1_000_000_000;
    }
}
