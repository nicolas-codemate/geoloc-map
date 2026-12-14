<?php

declare(strict_types=1);


namespace App\Model;

final readonly class MapConfig implements MapConfigInterface
{
    /**
     * @var GeolocatedObjectInterface[]
     */
    public array $geolocatedObjects;

    public const string DEFAULT_CUSTOM_MESSAGE = 'Aucune donnée de géolocalisation';
    // Coordinate of a pivot map that gives none, not the starting view of a new map
    public const float DEFAULT_COORDINATE = 0.;
    public const int DEFAULT_ZOOM_LEVEL = 12;
    public const int DEFAULT_REFRESH_INTERVAL = 5000;
    public const int DEFAULT_LAST_KNOWN_POSITION_MAX_AGE = 600;

    public function __construct(
        public string $mapName,
        public Coordinates $defaultCoordinates,
        public int $defaultZoomLevel,
        public int $refreshInterval,
        public int $lastKnownPositionMaxAge,
        public TimeRuleContainer $timeRuleContainer,
        public ?string $customMessage = null,
        public ?ManualClosure $manualClosure = null,
        GeolocatedObjectInterface ...$geolocatedObjects,
    ) {
        $this->geolocatedObjects = $geolocatedObjects;
    }
}
