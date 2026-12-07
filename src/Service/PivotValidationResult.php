<?php

declare(strict_types=1);

namespace App\Service;

final readonly class PivotValidationResult
{
    /**
     * @param list<array<string, mixed>> $acceptedMapConfigurations the maps with their defaults applied and their unknown keys dropped, empty whenever errors is not
     * @param list<string>               $errors
     * @param list<string>               $warnings
     */
    public function __construct(
        public array $acceptedMapConfigurations,
        public array $errors,
        public array $warnings,
    ) {
    }
}
