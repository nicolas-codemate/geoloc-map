<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\GeolocatedObjectInterface;
use App\Model\MapConfigInterface;

final class MapConfigDescriber
{
    /**
     * @return array<string, mixed>
     */
    public static function describeMapConfigWithoutSourceStatusKeys(MapConfigInterface $mapConfig): array
    {
        $mapConfigProperties = (array) $mapConfig;
        $mapConfigProperties['geolocatedObjects'] = array_map(
            static function (GeolocatedObjectInterface $geolocatedObject): array {
                $geolocatedObjectProperties = (array) $geolocatedObject;
                unset($geolocatedObjectProperties['sourceStatusKey']);

                return $geolocatedObjectProperties;
            },
            $mapConfig->geolocatedObjects,
        );

        return $mapConfigProperties;
    }
}
