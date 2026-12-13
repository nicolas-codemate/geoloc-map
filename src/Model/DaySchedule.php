<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;

final readonly class DaySchedule
{
    /**
     * @param DateTimeImmutable   $startOfDay           first instant of the calendar day in the application zone
     * @param list<OpeningPeriod> $openingPeriods
     * @param int|null            $decidingRulePosition 0-based, null when no rule applies to the day
     * @param DayMatcher|null     $particularDayMatcher the matcher that names the day when a rule cites it by a date or a holiday
     */
    public function __construct(
        public DateTimeImmutable $startOfDay,
        public array $openingPeriods,
        public ?int $decidingRulePosition,
        public ?DayMatcher $particularDayMatcher,
    ) {
    }

    public function isParticularDay(): bool
    {
        return null !== $this->particularDayMatcher;
    }
}
