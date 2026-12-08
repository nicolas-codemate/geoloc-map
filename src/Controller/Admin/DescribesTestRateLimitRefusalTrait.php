<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use DateTimeImmutable;

/**
 * For an AbstractController whose test action is limited to a number of tests per minute, and that holds a clock on real time in $rateLimiterClock:
 * the rate limiter computes its retry date from real time, not from the application clock.
 */
trait DescribesTestRateLimitRefusalTrait
{
    private function computeSecondsBeforeRetry(DateTimeImmutable $retryAfter): int
    {
        return max(1, $retryAfter->getTimestamp() - $this->rateLimiterClock->now()->getTimestamp());
    }

    private function describeTestRateLimitRefusal(int $secondsBeforeRetry): string
    {
        $secondsLabel = 1 === $secondsBeforeRetry ? '1 seconde' : $secondsBeforeRetry . ' secondes';

        return sprintf('Trop de tests en une minute. Réessayez dans %s.', $secondsLabel);
    }
}
