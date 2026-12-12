<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\GeolocationSourceState;
use App\Model\GeolocationSourceStatus;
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
        return $this->summarizeStatuses(count($objectNames), $this->geolocationSourceStatusStore->findEach($mapName, $objectNames));
    }

    /**
     * @param array<string, ?GeolocationSourceStatus> $statusesByObjectName as read by GeolocationSourceStatusStore::findEach()
     */
    public function summarizeStatuses(int $objectCount, array $statusesByObjectName): MapGeolocationSourcesSummary
    {
        $failingCount = 0;
        $withoutPositionCount = 0;

        foreach ($statusesByObjectName as $status) {
            match ($this->geolocationSourceStatusDescriber->determineState($status)) {
                GeolocationSourceState::Failing => ++$failingCount,
                GeolocationSourceState::NoPositionReceived => ++$withoutPositionCount,
                GeolocationSourceState::Receiving => null,
            };
        }

        return new MapGeolocationSourcesSummary($objectCount, $failingCount, $withoutPositionCount);
    }
}
