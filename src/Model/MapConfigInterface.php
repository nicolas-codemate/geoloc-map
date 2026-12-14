<?php

declare(strict_types=1);


namespace App\Model;


interface MapConfigInterface
{
    public string $mapName {
        get;
    }

    public Coordinates $defaultCoordinates {
        get;
    }

    public int $defaultZoomLevel {
        get;
    }

    public int $refreshInterval {
        get;
    }

    public int $lastKnownPositionMaxAge {
        get;
    }

    /**
     * @var GeolocatedObjectInterface[]
     */
    public array $geolocatedObjects {
        get;
    }

    public TimeRuleContainer $timeRuleContainer {
        get;
    }

    public ?string $customMessage {
        get;
    }

    public ?ManualClosure $manualClosure {
        get;
    }
}
