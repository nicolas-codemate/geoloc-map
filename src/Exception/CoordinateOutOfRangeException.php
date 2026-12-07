<?php

declare(strict_types=1);

namespace App\Exception;

use App\Security\DisplayedValueFormatter;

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
        return self::outOfRange('latitude', $latitudeValue, $latitudeValue, $longitudeValue);
    }

    public static function longitudeOutOfRange(mixed $latitudeValue, mixed $longitudeValue): self
    {
        return self::outOfRange('longitude', $longitudeValue, $latitudeValue, $longitudeValue);
    }

    private static function outOfRange(string $coordinateLabel, mixed $receivedValue, mixed $latitudeValue, mixed $longitudeValue): self
    {
        return new self(
            sprintf(
                'The %s is out of range (%s).',
                $coordinateLabel,
                DisplayedValueFormatter::encodeNonFiniteNumberAsTextOrAsJsonText($receivedValue),
            ),
            $coordinateLabel,
            $receivedValue,
            $latitudeValue,
            $longitudeValue,
        );
    }
}
