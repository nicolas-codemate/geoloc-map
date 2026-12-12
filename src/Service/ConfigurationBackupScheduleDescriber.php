<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\Weekday;
use Cron\CronExpression;
use LogicException;

final class ConfigurationBackupScheduleDescriber
{
    private const string NUMBER_PATTERN = '/^\d{1,2}$/';

    /**
     * Describes the common cron expressions (`0 3 * * *` as `chaque jour à 3h`) and returns null for any other one.
     */
    public static function describeInFrench(string $cronExpression): ?string
    {
        $lowercaseExpression = strtolower(trim($cronExpression));
        $normalizedExpression = CronExpression::MAPPINGS[$lowercaseExpression] ?? $lowercaseExpression;

        $fields = preg_split('/\s+/', $normalizedExpression);
        if (false === $fields || 5 !== count($fields)) {
            return null;
        }

        [$minute, $hour, $dayOfMonth, $month, $dayOfWeek] = $fields;
        if ('*' !== $dayOfMonth || '*' !== $month) {
            return null;
        }

        $minuteNumber = self::parseNumber($minute, 59);
        if (null === $minuteNumber) {
            return null;
        }

        if ('*' === $hour) {
            return '*' === $dayOfWeek ? 'toutes les heures' : null;
        }

        $hourNumber = self::parseNumber($hour, 23);
        if (null === $hourNumber) {
            return null;
        }

        $frenchTime = FrenchHourFormatter::formatPivotTime(sprintf('%02d:%02d', $hourNumber, $minuteNumber));

        if ('*' === $dayOfWeek) {
            return 'chaque jour à ' . $frenchTime;
        }

        $weekdayNumber = self::parseNumber($dayOfWeek, 7);
        if (null === $weekdayNumber) {
            return null;
        }

        return 'chaque ' . mb_strtolower(self::findWeekday($weekdayNumber)->getFrenchLabel()) . ' à ' . $frenchTime;
    }

    private static function findWeekday(int $cronWeekdayNumber): Weekday
    {
        return match ($cronWeekdayNumber) {
            0, 7 => Weekday::Sunday,
            1 => Weekday::Monday,
            2 => Weekday::Tuesday,
            3 => Weekday::Wednesday,
            4 => Weekday::Thursday,
            5 => Weekday::Friday,
            6 => Weekday::Saturday,
            default => throw new LogicException(sprintf('%d is not a cron weekday number.', $cronWeekdayNumber)),
        };
    }

    private static function parseNumber(string $field, int $maximum): ?int
    {
        if (1 !== preg_match(self::NUMBER_PATTERN, $field)) {
            return null;
        }

        $number = (int) $field;

        return $number <= $maximum ? $number : null;
    }
}
