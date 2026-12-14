<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Model\StoredMapPivot;
use App\Repository\MapDefinitionRepository;

final readonly class StoredMapPivotReader
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private GeolocatedObjectDefinitionLoader $geolocatedObjectDefinitionLoader,
        private MapDefinitionConverter $mapDefinitionConverter,
    ) {
    }

    public function read(MapDefinition $mapDefinition): StoredMapPivot
    {
        $geolocatedObjectsLoadResult = $this->geolocatedObjectDefinitionLoader->loadGeolocatedObjectsOfMap($mapDefinition);

        return new StoredMapPivot(
            mapName: $mapDefinition->getName(),
            pivotMapConfiguration: $this->mapDefinitionConverter->toPivot($mapDefinition, $geolocatedObjectsLoadResult->readableGeolocatedObjects),
            unreadableGeolocatedObjects: $geolocatedObjectsLoadResult->unreadableGeolocatedObjects,
        );
    }

    /**
     * @return list<StoredMapPivot>
     */
    public function readAll(): array
    {
        return array_map($this->read(...), $this->mapDefinitionRepository->findAllWithTimeRules());
    }
}
