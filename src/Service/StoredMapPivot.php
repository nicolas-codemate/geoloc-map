<?php

declare(strict_types=1);

namespace App\Service;

final readonly class StoredMapPivot
{
    /**
     * @param array<string, mixed>              $pivotMapConfiguration
     * @param list<UnreadableGeolocatedObject> $unreadableGeolocatedObjects
     */
    public function __construct(
        public string $mapName,
        public array $pivotMapConfiguration,
        public array $unreadableGeolocatedObjects,
    ) {
    }
}
