<?php

declare(strict_types=1);


namespace App\Model;

use Symfony\Component\Clock\DatePoint;

final readonly class Coordinates
{
    public const int MINIMUM_LATITUDE = -90;

    public const int MAXIMUM_LATITUDE = 90;

    public const int MINIMUM_LONGITUDE = -180;

    public const int MAXIMUM_LONGITUDE = 180;

    public const int DEFAULT_COORDINATE_DECIMALS = 7;

    public function __construct(
        public float $latitude,
        public float $longitude,
        public ?DatePoint $dateTime = null,
    ) {
    }

    public static function roundDefaultCoordinate(float $coordinate): float
    {
        $roundedCoordinate = round($coordinate, self::DEFAULT_COORDINATE_DECIMALS);

        // SQLite reads -0.0 back as 0.0.
        return 0.0 === $roundedCoordinate ? 0.0 : $roundedCoordinate;
    }
}
