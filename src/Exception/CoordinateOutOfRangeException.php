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
        return new self(
            sprintf('the latitude is out of range (%d to %d)', Coordinates::MINIMUM_LATITUDE, Coordinates::MAXIMUM_LATITUDE),
            coordinateLabel: 'latitude',
            receivedValue: $latitudeValue,
            latitudeValue: $latitudeValue,
            longitudeValue: $longitudeValue,
        );
    }

    public static function longitudeOutOfRange(mixed $latitudeValue, mixed $longitudeValue): self
    {
        return new self(
            sprintf('the longitude is out of range (%d to %d)', Coordinates::MINIMUM_LONGITUDE, Coordinates::MAXIMUM_LONGITUDE),
            coordinateLabel: 'longitude',
            receivedValue: $longitudeValue,
            latitudeValue: $latitudeValue,
            longitudeValue: $longitudeValue,
        );
    }
}
