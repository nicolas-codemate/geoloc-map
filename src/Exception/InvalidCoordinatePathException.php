<?php

declare(strict_types=1);


namespace App\Exception;

/**
 * The message quotes the configured path only, never the keys received from the source, so it can be logged.
 */
class InvalidCoordinatePathException extends \Exception
{
    /**
     * @param list<string>|null $availableKeys null when the value before the segment is not an object or a list
     */
    private function __construct(
        string $message,
        public readonly string $jsonPath,
        public readonly string $missingSegment,
        public readonly ?array $availableKeys,
    ) {
        parent::__construct(sprintf('Invalid coordinate path: %s', $message));
    }

    /**
     * @param list<int|string> $availableKeys
     */
    public static function segmentNotFound(string $missingSegment, string $jsonPath, array $availableKeys): self
    {
        return new self(
            sprintf('segment "%s" of path "%s" not found', $missingSegment, $jsonPath),
            $jsonPath,
            $missingSegment,
            array_map(strval(...), $availableKeys),
        );
    }

    public static function valueBeforeSegmentIsNotAnArray(string $missingSegment, string $jsonPath): self
    {
        return new self(
            sprintf('segment "%s" of path "%s" not found, the value before it is not an object or a list', $missingSegment, $jsonPath),
            $jsonPath,
            $missingSegment,
            null,
        );
    }
}
