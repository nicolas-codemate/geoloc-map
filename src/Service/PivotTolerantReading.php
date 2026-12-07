<?php

declare(strict_types=1);

namespace App\Service;

final readonly class PivotTolerantReading
{
    /**
     * @param array<int|string, mixed> $normalizedValue what the configuration holds once every invalid value has its default and every invalid day, slot, rule or object is dropped
     * @param list<string>             $warnings        one French message per value replaced or dropped, with its path
     */
    public function __construct(
        public array $normalizedValue,
        public array $warnings,
    ) {
    }
}
