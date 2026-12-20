<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\ManualClosure;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigurationSourceInterface;
use App\Service\RawMapConfigurationReaderInterface;

final class MutableMapConfigurationSource implements MapConfigurationSourceInterface, RawMapConfigurationReaderInterface
{
    private ?JsonMapConfigurationSource $replacementSource = null;

    /**
     * @var array<string, ManualClosure>
     */
    private array $manualClosuresByMapName = [];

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

    public function hasMapNamed(string $mapName): bool
    {
        return $this->currentSource()->hasMapNamed($mapName);
    }

    public function findManualClosureByMapName(string $mapName): ?ManualClosure
    {
        return $this->manualClosuresByMapName[$mapName] ?? null;
    }

    public function findSourceRevisionsByMapName(string $mapName): array
    {
        return [];
    }

    public function isFrozenUntilRestart(): bool
    {
        return false;
    }

    public function closeMapManually(string $mapName, ManualClosure $manualClosure): void
    {
        $this->manualClosuresByMapName[$mapName] = $manualClosure;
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
