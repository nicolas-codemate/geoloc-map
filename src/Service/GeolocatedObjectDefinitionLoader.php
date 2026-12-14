<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Model\GeolocatedObjectsLoadResult;
use App\Model\UnreadableGeolocatedObject;
use App\Repository\MapDefinitionRepository;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

final readonly class GeolocatedObjectDefinitionLoader
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
    ) {
    }

    /**
     * Loads the objects one by one: a value that cannot be decrypted (wrong key, altered value)
     * must not hide the other objects of the map.
     */
    public function loadGeolocatedObjectsOfMap(MapDefinition $mapDefinition): GeolocatedObjectsLoadResult
    {
        $readableGeolocatedObjects = [];
        $unreadableGeolocatedObjects = [];

        foreach ($this->mapDefinitionRepository->findGeolocatedObjectSummariesOfMap($mapDefinition) as $geolocatedObjectSummary) {
            try {
                $geolocatedObject = $this->mapDefinitionRepository->findGeolocatedObject($geolocatedObjectSummary['id']);
            } catch (KeyManagementExceptionInterface|ValueNotConvertible $exception) {
                $unreadableGeolocatedObjects[] = new UnreadableGeolocatedObject(
                    position: $geolocatedObjectSummary['position'],
                    name: $geolocatedObjectSummary['name'],
                    failureReason: $exception->getMessage(),
                );

                continue;
            }

            // Deleted between the two queries.
            if (null === $geolocatedObject) {
                continue;
            }

            $readableGeolocatedObjects[] = $geolocatedObject;
        }

        return new GeolocatedObjectsLoadResult($readableGeolocatedObjects, $unreadableGeolocatedObjects);
    }
}
