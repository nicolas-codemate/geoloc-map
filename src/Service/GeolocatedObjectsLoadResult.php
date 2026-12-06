<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\GeolocatedObjectDefinition;

final readonly class GeolocatedObjectsLoadResult
{
    /**
     * @param list<GeolocatedObjectDefinition>  $readableGeolocatedObjects
     * @param list<UnreadableGeolocatedObject> $unreadableGeolocatedObjects
     */
    public function __construct(
        public array $readableGeolocatedObjects,
        public array $unreadableGeolocatedObjects,
    ) {
    }
}
