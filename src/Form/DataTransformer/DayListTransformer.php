<?php

declare(strict_types=1);

namespace App\Form\DataTransformer;

use App\Enum\FrenchDateFormat;
use App\Model\DayMatcher;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * @implements DataTransformerInterface<list<string>, string>
 */
final readonly class DayListTransformer implements DataTransformerInterface
{
    private const string DATE_SEPARATOR_PATTERN = '/[' . FrenchTimeTransformer::SPACE_CHARACTERS . ',]+/u';

    public function transform(mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        $frenchDates = array_map($this->formatPivotDateInFrench(...), $this->sortAnnualDatesThenPreciseDates($value));

        return implode(', ', $frenchDates);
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

        return $this->sortAnnualDatesThenPreciseDates($pivotDates);
    }

    private function convertFrenchDateToPivotDate(string $frenchDate): string
    {
        $pivotDate = FrenchDateFormat::DayAndMonth->parseFrenchDate($frenchDate)
            ?? FrenchDateFormat::DayMonthAndYear->parseFrenchDate($frenchDate);
        if (null === $pivotDate) {
            throw new TransformationFailedException(sprintf('"%s" does not match the expected date format.', $frenchDate));
        }

        return $pivotDate;
    }

    private function formatPivotDateInFrench(string $pivotDate): string
    {
        $frenchDateFormat = 1 === preg_match(DayMatcher::FIXED_MONTH_DAY_PATTERN, $pivotDate)
            ? FrenchDateFormat::DayAndMonth
            : FrenchDateFormat::DayMonthAndYear;

        return $frenchDateFormat->formatPivotDate($pivotDate);
    }

    /**
     * @param list<string> $pivotDates
     *
     * @return list<string>
     */
    private function sortAnnualDatesThenPreciseDates(array $pivotDates): array
    {
        $annualDates = [];
        $preciseDates = [];
        foreach (array_unique($pivotDates) as $pivotDate) {
            if (1 === preg_match(DayMatcher::FIXED_MONTH_DAY_PATTERN, $pivotDate)) {
                $annualDates[] = $pivotDate;
            } else {
                $preciseDates[] = $pivotDate;
            }
        }

        sort($annualDates, SORT_STRING);
        sort($preciseDates, SORT_STRING);

        return [...$annualDates, ...$preciseDates];
    }
}
