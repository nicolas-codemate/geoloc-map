<?php

declare(strict_types=1);

namespace App\Service;

final readonly class MapConfigurationImportAnalysis
{
    /**
     * @param list<string>               $errors
     * @param list<string>               $warnings
     * @param list<array<string, mixed>> $normalizedMapConfigurations empty whenever errors is not
     * @param string                     $configurationFingerprint    of the stored configuration when the analysis ran
     */
    public function __construct(
        public array $errors,
        public array $warnings,
        public array $normalizedMapConfigurations,
        public ?MapConfigurationImportPreview $preview,
        public string $configurationFingerprint,
    ) {
    }

    public function hasErrors(): bool
    {
        return [] !== $this->errors;
    }
}
