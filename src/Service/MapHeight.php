<?php

declare(strict_types=1);

namespace App\Service;

final class MapHeight
{
    public const string QUERY_PARAMETER = 'height';

    /**
     * Above twice the height of an 8K screen, a map only wastes the visitor's memory, and from 2^53 the browser can
     * no longer send the height back exactly, which breaks every refresh of the map.
     */
    private const int MAXIMUM_IN_PIXELS = 10000;

    /**
     * Null when the value is not a whole number between 1 and the maximum: the map then takes its default height.
     */
    public static function readInPixels(mixed $height): ?int
    {
        if (!is_string($height) && !is_int($height)) {
            return null;
        }

        return filter_var($height, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAXIMUM_IN_PIXELS], 'flags' => FILTER_NULL_ON_FAILURE]);
    }
}
