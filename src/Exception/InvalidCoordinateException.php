<?php

declare(strict_types=1);


namespace App\Exception;

class InvalidCoordinateException extends \Exception
{
    protected function __construct(
        string $message,
        public readonly mixed $latitudeValue,
        public readonly mixed $longitudeValue,
    ) {
        parent::__construct(sprintf('Invalid coordinate: %s', $message));
    }

    public static function nonNumericValues(mixed $latitudeValue, mixed $longitudeValue): self
    {
        return new self(
            sprintf(
                'Invalid coordinate values (latitude: %s, longitude : %s).',
                json_encode($latitudeValue),
                json_encode($longitudeValue),
            ),
            $latitudeValue,
            $longitudeValue,
        );
    }
}
