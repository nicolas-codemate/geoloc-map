<?php

declare(strict_types=1);

namespace App\Form\DataTransformer;

use Symfony\Component\Form\DataTransformerInterface;

/**
 * @implements DataTransformerInterface<?string, string>
 */
final readonly class FrenchTimeTransformer implements DataTransformerInterface
{
    private const string HOURS_WITH_SEPARATOR_PATTERN = '/^(?<hours>\d{1,2})(?:\s*[hH:]\s*(?<minutes>\d{2})?)?$/';

    private const string HOURS_AND_MINUTES_WITHOUT_SEPARATOR_PATTERN = '/^(?<hours>\d{1,2})(?<minutes>\d{2})$/';

    private const int LAST_HOUR = 23;

    private const int LAST_MINUTE = 59;

    /**
     * Rewrites `8`, `8h`, `8h30`, `8:00` or `0830` as `HH:MM`, and returns any other value as typed.
     */
    public static function normalizeTime(string $time): string
    {
        $trimmedTime = trim($time);

        $isMatching = 1 === preg_match(self::HOURS_WITH_SEPARATOR_PATTERN, $trimmedTime, $matches)
            || 1 === preg_match(self::HOURS_AND_MINUTES_WITHOUT_SEPARATOR_PATTERN, $trimmedTime, $matches);
        if (!$isMatching) {
            return $time;
        }

        $hours = (int) $matches['hours'];
        $minutes = (int) ($matches['minutes'] ?? 0);
        if ($hours > self::LAST_HOUR || $minutes > self::LAST_MINUTE) {
            return $time;
        }

        return sprintf('%02d:%02d', $hours, $minutes);
    }

    public function transform(mixed $value): string
    {
        return $value ?? '';
    }

    public function reverseTransform(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return self::normalizeTime($value);
    }
}
