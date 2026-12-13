<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final readonly class OpeningPeriod
{
    /**
     * @param DateTimeImmutable $closesAt first closed instant, or the start of the next calendar day when the map is still open at midnight
     */
    public function __construct(
        public DateTimeImmutable $opensAt,
        public DateTimeImmutable $closesAt,
    ) {
    }
}
