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

        $tokens = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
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

        if (!DayMatcher::fromString($pivotDate)->designatesAnExistingDate()) {
            throw new TransformationFailedException(
                sprintf('"%s" is not an existing date.', $frenchDate),
                invalidMessage: $this->frenchDateFormat->getMissingDateMessage(),
                invalidMessageParameters: ['{{ value }}' => $this->frenchDateFormat->formatPivotDate($pivotDate)],
            );
        }

        return $pivotDate;
    }
}
