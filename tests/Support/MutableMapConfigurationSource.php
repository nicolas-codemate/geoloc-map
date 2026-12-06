<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigurationSourceInterface;
use App\Service\RawMapConfigurationReaderInterface;

final class MutableMapConfigurationSource implements MapConfigurationSourceInterface, RawMapConfigurationReaderInterface
{
    private ?JsonMapConfigurationSource $replacementSource = null;

    public function __construct(
        private readonly JsonMapConfigurationSource $decoratedSource,
    ) {
    }

    /**
     * @param array<int|string, mixed> $mapConfigurations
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

    public function readDecodedConfiguration(): array
    {
        return $this->currentSource()->readDecodedConfiguration();
    }

    private function currentSource(): JsonMapConfigurationSource
    {
        return $this->replacementSource ?? $this->decoratedSource;
    }
}
