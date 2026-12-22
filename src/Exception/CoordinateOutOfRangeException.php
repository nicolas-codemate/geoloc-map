<?php

declare(strict_types=1);

namespace App\Exception;

use App\Model\Coordinates;

final class CoordinateOutOfRangeException extends InvalidCoordinateException
{
    protected function __construct(
        string $message,
        public readonly string $coordinateLabel,
        public readonly mixed $receivedValue,
        mixed $latitudeValue,
        mixed $longitudeValue,
    ) {
        parent::__construct($message, $latitudeValue, $longitudeValue);
    }

    public static function latitudeOutOfRange(mixed $latitudeValue, mixed $longitudeValue): self
    {
        return self::outOfRange('latitude', Coordinates::MINIMUM_LATITUDE, Coordinates::MAXIMUM_LATITUDE, $latitudeValue, $latitudeValue, $longitudeValue);
    }

    public static function longitudeOutOfRange(mixed $latitudeValue, mixed $longitudeValue): self
    {
        return self::outOfRange('longitude', Coordinates::MINIMUM_LONGITUDE, Coordinates::MAXIMUM_LONGITUDE, $longitudeValue, $latitudeValue, $longitudeValue);
    }

    private static function outOfRange(string $coordinateLabel, int $minimum, int $maximum, mixed $receivedValue, mixed $latitudeValue, mixed $longitudeValue): self
    {
        return new self(
            sprintf('the %s is out of range (%d to %d)', $coordinateLabel, $minimum, $maximum),
            $coordinateLabel,
            $receivedValue,
            $latitudeValue,
            $longitudeValue,
        );
    }
}
