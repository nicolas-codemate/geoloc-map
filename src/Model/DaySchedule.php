<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final readonly class DaySchedule
{
    /**
     * @param DateTimeImmutable       $startOfDay           first instant of the calendar day in the application zone
     * @param list<OpeningPeriod>     $openingPeriods
     * @param list<WallClockInterval> $wallClockIntervals   the open minutes of the day as the clock shows them, sorted and not overlapping
     * @param int|null                $decidingRulePosition 0-based, null when no rule applies to the day
     * @param string|null             $particularDayName    set when a rule cites the day by a date or a holiday
     */
    public function __construct(
        public DateTimeImmutable $startOfDay,
        public array $openingPeriods,
        public array $wallClockIntervals,
        public ?int $decidingRulePosition,
        public ?string $particularDayName,
    ) {
    }

    public function isParticularDay(): bool
    {
        return null !== $this->particularDayName;
    }
}
