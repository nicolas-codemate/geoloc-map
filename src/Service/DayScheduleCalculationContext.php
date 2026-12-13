<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\TimeRange;
use App\Model\TimeRangeContainer;
use DateTimeImmutable;
use DateTimeZone;

final readonly class DayScheduleCalculationContext
{
    /**
     * @param array<int, TimeRange>   $timeRanges
     * @param list<string>            $candidateTimesOfDay
     * @param list<int>               $utcOffsets          every UTC offset of the zone during the calculated days
     * @param list<DateTimeImmutable> $clockChanges
     * @param DateTimeImmutable       $firstCalendarDay    midnight UTC of the calendar date of the first calculated day
     */
    public function __construct(
        public array $timeRanges,
        public TimeRangeContainer $timeRangeContainer,
        public array $candidateTimesOfDay,
        public array $utcOffsets,
        public array $clockChanges,
        public DateTimeZone $timeZone,
        public DateTimeImmutable $firstCalendarDay,
    ) {
    }
}
