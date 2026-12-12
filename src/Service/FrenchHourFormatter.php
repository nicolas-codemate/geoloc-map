<?php

declare(strict_types=1);

namespace App\Service;

use DateTimeInterface;

final class FrenchHourFormatter
{
    private const string PIVOT_TIME_PATTERN = '/^(\d{2}):(\d{2})$/';

    /**
     * Rewrites `08:30` as `8h30`, `08:00` as `8h` and `00:00` as `0h`, and returns any other value as given.
     */
    public static function formatPivotTime(string $pivotTime): string
    {
        if (1 !== preg_match(self::PIVOT_TIME_PATTERN, $pivotTime, $matches)) {
            return $pivotTime;
        }

        $hours = (int) $matches[1];
        $minutes = $matches[2];
        $minutesSuffix = '00' === $minutes ? '' : $minutes;

        return $hours . 'h' . $minutesSuffix;
    }

    public static function formatInstant(DateTimeInterface $instant): string
    {
        return self::formatPivotTime($instant->format('H:i'));
    }
}
