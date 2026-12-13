<?php

declare(strict_types=1);

namespace App\Service;

final class FrenchListJoiner
{
    /**
     * Joins `['a', 'b', 'c']` as `a, b et c`.
     *
     * @param list<string> $parts
     */
    public static function joinWithCommasAndAnd(array $parts): string
    {
        if (count($parts) <= 1) {
            return implode('', $parts);
        }

        $lastPart = array_pop($parts);

        return sprintf('%s et %s', implode(', ', $parts), $lastPart);
    }
}
