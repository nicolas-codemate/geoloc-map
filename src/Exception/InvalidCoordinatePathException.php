<?php

declare(strict_types=1);


namespace App\Exception;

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
     * @param array<int, int|string> $availableKeys
     */
    public static function segmentNotFound(string $missingSegment, string $jsonPath, array $availableKeys): self
    {
        $availableKeys = array_map(strval(...), array_values($availableKeys));
        $availableKeysAsText = '"' . implode('", "', $availableKeys) . '"';

        return new self(
            sprintf('Segment "%s" of path "%s" not found. Available keys at this level: %s', $missingSegment, $jsonPath, $availableKeysAsText),
            $jsonPath,
            $missingSegment,
            $availableKeys,
        );
    }

    public static function valueBeforeSegmentIsNotAnArray(string $missingSegment, string $jsonPath): self
    {
        return new self(
            sprintf('Segment "%s" of path "%s" not found: the value before it is not an object or a list.', $missingSegment, $jsonPath),
            $jsonPath,
            $missingSegment,
            null,
        );
    }
}
