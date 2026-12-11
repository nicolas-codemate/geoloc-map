<?php

declare(strict_types=1);

namespace App\Form\DataTransformer;

use App\Enum\FrenchDateFormat;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * @implements DataTransformerInterface<list<string>, string>
 */
final readonly class DayListTransformer implements DataTransformerInterface
{
    /**
     * `\s` holds U+FEFF in JavaScript and U+0085 and U+180E in PCRE: all three are listed, here and in the page,
     * so that the summary of the page reads the dates the server reads.
     */
    private const string DATE_SEPARATOR_PATTERN = '/[\s\x{0085}\x{180E}\x{FEFF},]+/u';

    public function __construct(private FrenchDateFormat $frenchDateFormat)
    {
    }

    public function transform(mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        return implode(', ', array_map($this->frenchDateFormat->formatPivotDate(...), $value));
    }

    /**
     * @return list<string>
     */
    public function reverseTransform(mixed $value): array
    {
        if (null === $value || '' === $value) {
            return [];
        }

        $tokens = preg_split(self::DATE_SEPARATOR_PATTERN, $value, -1, PREG_SPLIT_NO_EMPTY);
        if (false === $tokens) {
            throw new TransformationFailedException('The day list cannot be split.');
        }

        $pivotDates = [];
        foreach ($tokens as $token) {
            $pivotDates[] = $this->convertFrenchDateToPivotDate($token);
        }

        return $pivotDates;
    }

    private function convertFrenchDateToPivotDate(string $frenchDate): string
    {
        $pivotDate = $this->frenchDateFormat->parseFrenchDate($frenchDate);
        if (null === $pivotDate) {
            throw new TransformationFailedException(sprintf('"%s" does not match the expected date format.', $frenchDate));
        }

        return $pivotDate;
    }
}
