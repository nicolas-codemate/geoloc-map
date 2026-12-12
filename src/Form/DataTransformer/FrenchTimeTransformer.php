<?php

declare(strict_types=1);

namespace App\Form\DataTransformer;

use App\Service\FrenchHourFormatter;
use Symfony\Component\Form\DataTransformerInterface;

/**
 * @implements DataTransformerInterface<?string, string>
 */
final readonly class FrenchTimeTransformer implements DataTransformerInterface
{
    /**
     * `\s` holds U+FEFF in JavaScript and U+0085 and U+180E in PCRE: all three are listed, here and in the page,
     * so that the page and the server read the same times and the same date lists.
     */
    public const string SPACE_CHARACTERS = '\s\x{0085}\x{180E}\x{FEFF}';

    private const string OPTIONAL_SPACES = '[' . self::SPACE_CHARACTERS . ']*';

    private const string HOURS_WITH_SEPARATOR_PATTERN = '/^' . self::OPTIONAL_SPACES . '(?<hours>[0-9]{1,2})(?:' . self::OPTIONAL_SPACES . '[hH:]' . self::OPTIONAL_SPACES . '(?<minutes>[0-9]{2})?)?' . self::OPTIONAL_SPACES . '$/u';

    private const string HOURS_AND_MINUTES_WITHOUT_SEPARATOR_PATTERN = '/^' . self::OPTIONAL_SPACES . '(?<hours>[0-9]{1,2})(?<minutes>[0-9]{2})' . self::OPTIONAL_SPACES . '$/u';

    private const int LAST_HOUR = 23;

    private const int LAST_MINUTE = 59;

    /**
     * Rewrites `8`, `8h`, `8h30`, `8:00` or `0830` as `HH:MM`, and returns any other value as typed.
     */
    private function normalizeTime(string $time): string
    {
        $isMatching = 1 === preg_match(self::HOURS_WITH_SEPARATOR_PATTERN, $time, $matches)
            || 1 === preg_match(self::HOURS_AND_MINUTES_WITHOUT_SEPARATOR_PATTERN, $time, $matches);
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
        if (null === $value || '' === $value) {
            return '';
        }

        return FrenchHourFormatter::formatPivotTime($value);
    }

    public function reverseTransform(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return $this->normalizeTime($value);
    }
}
