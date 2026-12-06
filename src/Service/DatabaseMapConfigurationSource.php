<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Repository\MapDefinitionRepository;
use Psr\Log\LoggerInterface;

final readonly class DatabaseMapConfigurationSource implements MapConfigurationSourceInterface
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private MapDefinitionConverter $mapDefinitionConverter,
        private GeolocatedObjectDefinitionLoader $geolocatedObjectDefinitionLoader,
        private LoggerInterface $logger,
    ) {
    }

    public function findByMapName(string $mapName): ?array
    {
        $mapDefinition = $this->mapDefinitionRepository->findOneWithTimeRulesByName($mapName);
        if (null === $mapDefinition) {
            return null;
        }

        return $this->toPivotWithReadableGeolocatedObjects($mapDefinition);
    }

    public function findAll(): array
    {
        $mapDefinitions = $this->mapDefinitionRepository->findAllWithTimeRules();

        return array_map($this->toPivotWithReadableGeolocatedObjects(...), $mapDefinitions);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPivotWithReadableGeolocatedObjects(MapDefinition $mapDefinition): array
    {
        $geolocatedObjectsLoadResult = $this->geolocatedObjectDefinitionLoader->loadGeolocatedObjectsOfMap($mapDefinition);

        foreach ($geolocatedObjectsLoadResult->unreadableGeolocatedObjects as $unreadableGeolocatedObject) {
            $this->logger->error(sprintf(
                'Geolocated object "%s" (position %d) of map "%s" cannot be decrypted and is skipped: %s Check GEOLOC_ENCRYPTION_KEY.',
                $unreadableGeolocatedObject->name,
                $unreadableGeolocatedObject->position,
                $mapDefinition->getName(),
                $unreadableGeolocatedObject->failureReason,
            ));
        }

        return $this->mapDefinitionConverter->toPivot($mapDefinition, $geolocatedObjectsLoadResult->readableGeolocatedObjects);
    }
}
