<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\DayMatcherType;
use App\Enum\FrenchHoliday;
use App\Enum\Weekday;

final class CoveredDays
{
    /**
     * @var array<string, true>
     */
    private array $weekdays = [];

    private bool $allFrenchHolidays = false;

    /**
     * @var array<string, true>
     */
    private array $holidayKeywords = [];

    /**
     * @var array<string, true>
     */
    private array $fixedMonthDays = [];

    /**
     * @var array<string, true>
     */
    private array $fullDates = [];

    public function add(DayMatcher $dayMatcher): void
    {
        match ($dayMatcher->getType()) {
            DayMatcherType::DayOfWeek => $this->weekdays[$dayMatcher->getWeekday()->value] = true,
            DayMatcherType::AllFrenchHolidays => $this->allFrenchHolidays = true,
            DayMatcherType::Holiday => $this->holidayKeywords[$dayMatcher->getHoliday()->getKeyword()] = true,
            DayMatcherType::FixedMonthDay => $this->fixedMonthDays[$dayMatcher->getFixedMonthDay()] = true,
            DayMatcherType::FullDate => $this->fullDates[$dayMatcher->getFullDate()] = true,
        };
    }

    public function coversEveryWeekday(): bool
    {
        return count($this->weekdays) === count(Weekday::cases());
    }

    public function coversWeekday(Weekday $weekday): bool
    {
        return isset($this->weekdays[$weekday->value]);
    }

    public function coversAllFrenchHolidays(): bool
    {
        return $this->allFrenchHolidays;
    }

    public function coversHoliday(FrenchHoliday $holiday): bool
    {
        return isset($this->holidayKeywords[$holiday->getKeyword()]);
    }

    public function coversFixedMonthDay(string $fixedMonthDay): bool
    {
        return isset($this->fixedMonthDays[$fixedMonthDay]);
    }

    public function coversFullDate(string $fullDate): bool
    {
        return isset($this->fullDates[$fullDate]);
    }
}
