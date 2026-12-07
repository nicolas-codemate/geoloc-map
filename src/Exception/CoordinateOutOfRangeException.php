<?php

declare(strict_types=1);

namespace App\Exception;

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

    public static function outOfRange(string $coordinateLabel, mixed $receivedValue, mixed $latitudeValue, mixed $longitudeValue): self
    {
        $describedValue = is_float($receivedValue) && !is_finite($receivedValue)
            ? (string) $receivedValue
            : json_encode($receivedValue);

        return new self(
            sprintf('The %s is out of range (%s).', $coordinateLabel, $describedValue),
            $coordinateLabel,
            $receivedValue,
            $latitudeValue,
            $longitudeValue,
        );
    }
}
