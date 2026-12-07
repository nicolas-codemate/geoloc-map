<?php

declare(strict_types=1);

namespace App\Security;

final class DisplayedValueFormatter
{
    public const int MAXIMUM_DISPLAYED_VALUE_LENGTH = 100;

    private const string TRUNCATION_MARK = '…';

    public static function encodeAsJsonText(mixed $value): string
    {
        $encodedValue = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return false === $encodedValue ? '' : $encodedValue;
    }

    public static function isNonFiniteNumber(mixed $value): bool
    {
        return is_float($value) && !is_finite($value);
    }

    public static function encodeNonFiniteNumberAsTextOrAsJsonText(mixed $value): string
    {
        if (self::isNonFiniteNumber($value)) {
            return (string) $value;
        }

        return self::encodeAsJsonText($value);
    }

    public static function truncate(string $text, int $maximumLength = self::MAXIMUM_DISPLAYED_VALUE_LENGTH): string
    {
        if (mb_strlen($text) <= $maximumLength) {
            return $text;
        }

        return mb_substr($text, 0, $maximumLength) . self::TRUNCATION_MARK;
    }
}
