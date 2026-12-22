<?php

declare(strict_types=1);

namespace App\Model;

final readonly class MapConfigurationImportAnalysisResult
{
    /**
     * @param list<string>               $errors
     * @param list<string>               $warnings
     * @param list<array<string, mixed>> $normalizedMapConfigurations the maps with their defaults applied and their unknown keys dropped, empty whenever errors is not
     */
    public function __construct(
        public array $errors,
        public array $warnings,
        public array $normalizedMapConfigurations,
    ) {
    }

    public function hasErrors(): bool
    {
        return [] !== $this->errors;
    }

    public function countMaps(): int
    {
        return count($this->normalizedMapConfigurations);
    }

    /**
     * e.g. 2 cartes
     */
    public function describeMapCountInFrench(): string
    {
        $mapCount = $this->countMaps();

        return sprintf('%d %s', $mapCount, $mapCount > 1 ? 'cartes' : 'carte');
    }
}
