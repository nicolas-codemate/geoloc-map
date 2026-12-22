<?php

declare(strict_types=1);

namespace App\Model;

final readonly class MapConfigurationImportAnalysisResult
{
    /**
     * @param list<string>               $errors
     * @param list<string>               $warnings
     * @param list<array<string, mixed>> $normalizedMapConfigurations empty whenever errors is not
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

    /**
     * e.g. 2 cartes
     */
    public function describeMapCountInFrench(): string
    {
        $mapCount = count($this->normalizedMapConfigurations);

        return sprintf('%d %s', $mapCount, $mapCount > 1 ? 'cartes' : 'carte');
    }
}
