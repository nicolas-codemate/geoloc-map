<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\MapConfigurationSourceInterface;

final class MutableMapConfigurationSource implements MapConfigurationSourceInterface
{
    /**
     * @var list<array<string, mixed>>|null
     */
    private ?array $replacementMapConfigurations = null;

    public function __construct(
        private readonly MapConfigurationSourceInterface $decoratedSource,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $mapConfigurations
     */
    public function replaceMapConfigurations(array $mapConfigurations): void
    {
        $this->replacementMapConfigurations = $mapConfigurations;
    }

    public function findByMapName(string $mapName): ?array
    {
        if (null === $this->replacementMapConfigurations) {
            return $this->decoratedSource->findByMapName($mapName);
        }

        return array_find(
            $this->replacementMapConfigurations,
            static fn(array $mapConfiguration) => ($mapConfiguration['mapName'] ?? null) === $mapName,
        );
    }

    public function findAll(): array
    {
        return $this->replacementMapConfigurations ?? $this->decoratedSource->findAll();
    }
}
