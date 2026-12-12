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
     * @param list<array{id: int, name: string}> $mapSummaries
     * @param array<int, list<string>> $objectNamesByMapId object names keyed by map id
     *
     * @return array<int, MapGeolocationSourcesSummary> keyed by map id
     */
    public function summarizeEachMap(array $mapSummaries, array $objectNamesByMapId): array
    {
        $sourcesSummariesByMapId = [];
        foreach ($mapSummaries as $mapSummary) {
            $sourcesSummariesByMapId[$mapSummary['id']] = $this->summarize($mapSummary['name'], $objectNamesByMapId[$mapSummary['id']] ?? []);
        }

        return $sourcesSummariesByMapId;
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
