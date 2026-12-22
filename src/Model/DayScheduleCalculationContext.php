<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;
use DateTimeZone;

final readonly class DayScheduleCalculationContext
{
    /**
     * @param list<int>               $utcOffsets       every UTC offset of the zone during the calculated days
     * @param list<DateTimeImmutable> $clockChanges
     * @param DateTimeImmutable       $firstCalendarDay midnight UTC of the calendar date of the first calculated day
     */
    public function __construct(
        public TimeRuleContainer $timeRuleContainer,
        public array $utcOffsets,
        public array $clockChanges,
        public DateTimeZone $timeZone,
        public DateTimeImmutable $firstCalendarDay,
    ) {
    }
}
