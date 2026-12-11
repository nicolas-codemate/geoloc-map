<?php

declare(strict_types=1);

namespace App\Enum;

use App\Model\DayMatcher;

enum FrenchDateFormat
{
    case DayAndMonth;
    case DayMonthAndYear;

    public function formatPivotDate(string $pivotDate): string
    {
        $pivotPattern = match ($this) {
            self::DayAndMonth => DayMatcher::FIXED_MONTH_DAY_PATTERN,
            self::DayMonthAndYear => DayMatcher::FULL_DATE_PATTERN,
        };

        if (1 !== preg_match($pivotPattern, $pivotDate)) {
            return $pivotDate;
        }

        return match ($this) {
            self::DayAndMonth => $this->formatMonthAndDay($pivotDate),
            self::DayMonthAndYear => $this->formatYearMonthAndDay($pivotDate),
        };
    }

    public function parseFrenchDate(string $frenchDate): ?string
    {
        return match ($this) {
            self::DayAndMonth => $this->parseDayAndMonth($frenchDate),
            self::DayMonthAndYear => $this->parseDayMonthAndYear($frenchDate),
        };
    }

    public function getMissingDateMessage(): string
    {
        return match ($this) {
            self::DayAndMonth => "La date annuelle «\u{202F}{{ value }}\u{202F}» n'existe pas.",
            self::DayMonthAndYear => "La date «\u{202F}{{ value }}\u{202F}» n'existe pas.",
        };
    }

    private function formatMonthAndDay(string $monthAndDay): string
    {
        [$month, $day] = explode('-', $monthAndDay);

        return sprintf('%s/%s', $day, $month);
    }

    private function formatYearMonthAndDay(string $yearMonthAndDay): string
    {
        [$year, $month, $day] = explode('-', $yearMonthAndDay);

        return sprintf('%s/%s/%s', $day, $month, $year);
    }

    private function parseDayAndMonth(string $frenchDate): ?string
    {
        if (1 !== preg_match('/^(\d{1,2})\/(\d{1,2})$/', $frenchDate, $matches)) {
            return null;
        }

        return sprintf('%02d-%02d', (int) $matches[2], (int) $matches[1]);
    }

    private function parseDayMonthAndYear(string $frenchDate): ?string
    {
        if (1 !== preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $frenchDate, $matches)) {
            return null;
        }

        return sprintf('%s-%02d-%02d', $matches[3], (int) $matches[2], (int) $matches[1]);
    }
}
