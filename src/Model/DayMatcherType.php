<?php

declare(strict_types=1);

namespace App\Model;

enum DayMatcherType
{
    case DayOfWeek;
    case FixedMonthDay;
    case FullDate;
    case Holiday;
    case AllFrenchHolidays;

    /**
     * Lowest rank names the day first; null for a matcher that does not make the day a particular day.
     */
    public function getParticularDayNamingRank(): ?int
    {
        return match ($this) {
            self::DayOfWeek => null,
            self::Holiday, self::AllFrenchHolidays => 0,
            self::FixedMonthDay => 1,
            self::FullDate => 2,
        };
    }
}
