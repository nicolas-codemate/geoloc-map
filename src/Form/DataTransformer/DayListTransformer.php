<?php

declare(strict_types=1);

namespace App\Form\DataTransformer;

use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * @implements DataTransformerInterface<list<string>, string>
 */
final readonly class DayListTransformer implements DataTransformerInterface
{
    public function __construct(private string $tokenPattern)
    {
    }

    public function transform(mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        return implode(', ', $value);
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

        foreach ($tokens as $token) {
            if (1 !== preg_match($this->tokenPattern, $token)) {
                throw new TransformationFailedException(sprintf('"%s" does not match the expected day format.', $token));
            }
        }

        return $tokens;
    }
}
