<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigurationSourceInterface;

final class MutableMapConfigurationSource implements MapConfigurationSourceInterface
{
    private ?MapConfigurationSourceInterface $replacementSource = null;

    public function __construct(
        private readonly MapConfigurationSourceInterface $decoratedSource,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $mapConfigurations
     */
    public function replaceMapConfigurations(array $mapConfigurations): void
    {
        $this->replacementSource = new JsonMapConfigurationSource($mapConfigurations);
    }

    public function findByMapName(string $mapName): ?array
    {
        return $this->currentSource()->findByMapName($mapName);
    }

    public function findAll(): array
    {
        return $this->currentSource()->findAll();
    }

    private function currentSource(): MapConfigurationSourceInterface
    {
        return $this->replacementSource ?? $this->decoratedSource;
    }
}
