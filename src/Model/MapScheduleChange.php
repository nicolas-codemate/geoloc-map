<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\ScheduleChangeDirection;
use DateTimeImmutable;

final readonly class MapScheduleChange
{
    /**
     * @param DateTimeImmutable $changeAt first instant of the new state
     */
    public function __construct(
        public DateTimeImmutable $changeAt,
        public ScheduleChangeDirection $direction,
    ) {
    }
}
