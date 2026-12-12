<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\GeolocationSourceState;
use App\Model\MapGeolocationSourcesSummary;

final readonly class MapGeolocationSourcesSummarizer
{
    public function __construct(
        private GeolocationSourceStatusStore $geolocationSourceStatusStore,
        private GeolocationSourceStatusDescriber $geolocationSourceStatusDescriber,
    ) {
    }

    /**
     * @param list<string> $objectNames
     */
    public function summarize(string $mapName, array $objectNames): MapGeolocationSourcesSummary
    {
        $failingCount = 0;
        $withoutPositionCount = 0;

        foreach ($this->geolocationSourceStatusStore->findEach($mapName, $objectNames) as $status) {
            match ($this->geolocationSourceStatusDescriber->determineState($status)) {
                GeolocationSourceState::Failing => ++$failingCount,
                GeolocationSourceState::NoPositionReceived => ++$withoutPositionCount,
                GeolocationSourceState::Receiving => null,
            };
        }

        return new MapGeolocationSourcesSummary(count($objectNames), $failingCount, $withoutPositionCount);
    }
}
