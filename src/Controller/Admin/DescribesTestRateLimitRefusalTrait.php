<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use DateTimeImmutable;

/**
 * For an AbstractController that holds the ClockInterface in $clock and whose test action is limited to a number of tests per minute.
 */
trait DescribesTestRateLimitRefusalTrait
{
    private function computeSecondsBeforeRetry(DateTimeImmutable $retryAfter): int
    {
        return max(1, $retryAfter->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    private function describeTestRateLimitRefusal(int $secondsBeforeRetry): string
    {
        $secondsLabel = 1 === $secondsBeforeRetry ? '1 seconde' : $secondsBeforeRetry . ' secondes';

        return sprintf('Trop de tests en une minute. Réessayez dans %s.', $secondsLabel);
    }
}
