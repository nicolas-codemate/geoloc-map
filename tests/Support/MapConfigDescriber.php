<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\GeolocatedObject;
use App\Model\MapConfig;

final class MapConfigDescriber
{
    /**
     * @return array<string, mixed>
     */
    public static function describeMapConfigWithoutSourceStatusKeys(MapConfig $mapConfig): array
    {
        $mapConfigProperties = (array) $mapConfig;
        $mapConfigProperties['geolocatedObjects'] = array_map(
            static function (GeolocatedObject $geolocatedObject): array {
                $geolocatedObjectProperties = (array) $geolocatedObject;
                unset($geolocatedObjectProperties['sourceStatusKey']);

                return $geolocatedObjectProperties;
            },
            $mapConfig->geolocatedObjects,
        );

        return $mapConfigProperties;
    }
}
