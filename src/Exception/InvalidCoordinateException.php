<?php

declare(strict_types=1);


namespace App\Exception;

/**
 * The message tells what is wrong without quoting the received values, so it can be logged.
 */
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
        $problems = [];
        if (!is_numeric($latitudeValue)) {
            $problems[] = sprintf('the latitude is not a number (type received: %s)', get_debug_type($latitudeValue));
        }
        if (!is_numeric($longitudeValue)) {
            $problems[] = sprintf('the longitude is not a number (type received: %s)', get_debug_type($longitudeValue));
        }

        return new self(implode(', ', $problems), $latitudeValue, $longitudeValue);
    }
}
