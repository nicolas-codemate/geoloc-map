<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * An object read through HTTP needs an absolute url and two coordinate paths, in the form and in GEOLOC_OBJECTS.
 */
final class HttpSourceRequirements
{
    /**
     * @return array{url: Constraint, latitude_json_path: Constraint, longitude_json_path: Constraint}
     */
    public static function constraintsByPivotKey(): array
    {
        return [
            'url' => new GeolocatedObjectUrlRequirements(),
            'latitude_json_path' => new CoordinateJsonPathRequirements(),
            'longitude_json_path' => new CoordinateJsonPathRequirements(),
        ];
    }
}
