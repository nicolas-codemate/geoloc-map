<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\MapConfig;

/**
 * Gives a test map the keys PivotMapConfigurationValidator adds before a map is stored, and nothing else:
 * its time rules and objects reach MapDefinitionConverter as written.
 */
final class PivotMapConfigurationCompleter
{
    /**
     * @param array<string, mixed> $pivotMapConfiguration
     *
     * @return array<string, mixed>
     */
    public static function completeMapForStorage(array $pivotMapConfiguration): array
    {
        return $pivotMapConfiguration + [
            'default_latitude' => MapConfig::DEFAULT_COORDINATE,
            'default_longitude' => MapConfig::DEFAULT_COORDINATE,
            'default_zoom_level' => MapConfig::DEFAULT_ZOOM_LEVEL,
            'refresh_interval' => MapConfig::DEFAULT_REFRESH_INTERVAL,
            'last_known_position_max_age' => MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE,
            'objects' => [],
        ];
    }
}
