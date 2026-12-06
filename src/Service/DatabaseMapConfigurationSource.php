<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\MapDefinitionRepository;

final readonly class DatabaseMapConfigurationSource implements MapConfigurationSourceInterface
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private MapDefinitionConverter $mapDefinitionConverter,
    ) {
    }

    public function findByMapName(string $mapName): ?array
    {
        $mapDefinition = $this->mapDefinitionRepository->findOneWithTimeRulesAndGeolocatedObjectsByName($mapName);
        if (null === $mapDefinition) {
            return null;
        }

        return $this->mapDefinitionConverter->toPivot($mapDefinition);
    }

    public function findAll(): array
    {
        $mapDefinitions = $this->mapDefinitionRepository->findAllWithTimeRulesAndGeolocatedObjects();

        return array_map($this->mapDefinitionConverter->toPivot(...), $mapDefinitions);
    }
}
