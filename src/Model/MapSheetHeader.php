<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\MapOpeningState;

/**
 * The header shared by the settings, objects and time rules pages of one map.
 */
final readonly class MapSheetHeader
{
    /**
     * @param string $name the saved name, so a refused rename keeps showing the current public address
     */
    public function __construct(
        public int $id,
        public string $name,
        public MapOpeningState $openingState,
        public ?string $publicUrl,
        public int $geolocatedObjectCount,
        public int $timeRuleCount,
        public MapGeolocationSourcesSummary $sourcesSummary,
    ) {
    }
}
