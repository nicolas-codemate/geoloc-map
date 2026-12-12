<?php

declare(strict_types=1);

namespace App\Service;

final class ConfigurationBackupScheduleDescriber
{
    private const array FRENCH_WEEKDAY_NAMES = [
        0 => 'dimanche',
        1 => 'lundi',
        2 => 'mardi',
        3 => 'mercredi',
        4 => 'jeudi',
        5 => 'vendredi',
        6 => 'samedi',
    ];

    private const string NUMBER_PATTERN = '/^\d{1,2}$/';

    /**
     * Describes the common cron expressions (`0 3 * * *` as `chaque jour à 3h`) and returns null for any other one.
     */
    public static function describeInFrench(string $cronExpression): ?string
    {
        $normalizedExpression = strtolower(trim($cronExpression));

        if ('@daily' === $normalizedExpression || '@midnight' === $normalizedExpression) {
            return 'chaque jour à ' . FrenchHourFormatter::formatPivotTime('00:00');
        }

        if ('@hourly' === $normalizedExpression) {
            return 'toutes les heures';
        }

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

        return 'chaque ' . self::FRENCH_WEEKDAY_NAMES[$weekdayNumber % 7] . ' à ' . $frenchTime;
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
