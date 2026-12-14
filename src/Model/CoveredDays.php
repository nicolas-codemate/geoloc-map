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
    private array $monthDays = [];

    /**
     * @var array<string, true>
     */
    private array $fullDates = [];

    public function add(DayMatcher $dayMatcher): void
    {
        $day = (string) $dayMatcher;

        match ($dayMatcher->getType()) {
            DayMatcherType::DayOfWeek => $this->weekdays[$day] = true,
            DayMatcherType::AllFrenchHolidays => $this->allFrenchHolidays = true,
            DayMatcherType::Holiday => $this->holidayKeywords[$day] = true,
            DayMatcherType::FixedMonthDay => $this->monthDays[$day] = true,
            DayMatcherType::FullDate => $this->fullDates[$day] = true,
        };
    }

    public function coversEveryWeekday(): bool
    {
        return count($this->weekdays) === count(Weekday::cases());
    }

    public function coversWeekday(string $weekdayName): bool
    {
        return isset($this->weekdays[$weekdayName]);
    }

    public function coversAllFrenchHolidays(): bool
    {
        return $this->allFrenchHolidays;
    }

    public function coversHoliday(FrenchHoliday $holiday): bool
    {
        return isset($this->holidayKeywords[$holiday->getKeyword()]);
    }

    public function coversMonthDay(string $monthDay): bool
    {
        return isset($this->monthDays[$monthDay]);
    }

    public function coversFullDate(string $fullDate): bool
    {
        return isset($this->fullDates[$fullDate]);
    }
}
