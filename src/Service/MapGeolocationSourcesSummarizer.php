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
     * @param list<string> $sourceRevisions
     */
    public function summarize(array $sourceRevisions): MapGeolocationSourcesSummary
    {
        return $this->summarizeStatuses(count($sourceRevisions), $this->geolocationSourceStatusStore->findEach($sourceRevisions));
    }

    /**
     * @param list<array{id: int}> $mapSummaries
     * @param array<int, list<string>> $sourceRevisionsByMapId source revisions keyed by map id
     *
     * @return array<int, MapGeolocationSourcesSummary> keyed by map id
     */
    public function summarizeEachMap(array $mapSummaries, array $sourceRevisionsByMapId): array
    {
        $sourcesSummariesByMapId = [];
        foreach ($mapSummaries as $mapSummary) {
            $sourcesSummariesByMapId[$mapSummary['id']] = $this->summarize($sourceRevisionsByMapId[$mapSummary['id']] ?? []);
        }

        return $sourcesSummariesByMapId;
    }

    /**
     * @param array<string, ?GeolocationSourceStatus> $statusesBySourceRevision as read by GeolocationSourceStatusStore::findEach()
     */
    public function summarizeStatuses(int $objectCount, array $statusesBySourceRevision): MapGeolocationSourcesSummary
    {
        $failingCount = 0;
        $withoutPositionCount = 0;

        foreach ($statusesBySourceRevision as $status) {
            match ($this->geolocationSourceStatusDescriber->determineState($status)) {
                GeolocationSourceState::Failing => ++$failingCount,
                GeolocationSourceState::NoPositionReceived => ++$withoutPositionCount,
                GeolocationSourceState::Receiving => null,
            };
        }

        return new MapGeolocationSourcesSummary($objectCount, $failingCount, $withoutPositionCount);
    }
}
