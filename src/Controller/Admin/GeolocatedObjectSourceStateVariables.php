<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\GeolocationSourceState;
use App\Enum\GeolocationSourceType;
use App\Model\MapGeolocationSourcesSummary;
use App\Model\SourceStateTextSegment;
use App\Repository\MapDefinitionRepository;
use App\Service\GeolocationSourceStatusDescriber;
use App\Service\GeolocationSourceStatusStore;
use App\Service\MapGeolocationSourcesSummarizer;
use Symfony\Component\Clock\ClockInterface;

/**
 * The source state of every object of one map, read from the position cache only.
 */
final readonly class GeolocatedObjectSourceStateVariables
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private GeolocationSourceStatusStore $geolocationSourceStatusStore,
        private GeolocationSourceStatusDescriber $geolocationSourceStatusDescriber,
        private MapGeolocationSourcesSummarizer $mapGeolocationSourcesSummarizer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{sourcesSummary: MapGeolocationSourcesSummary, geolocatedObjectRows: list<array{id: int, name: string, sourceTypeLabel: string, sourceState: GeolocationSourceState, sourceStateSegments: list<SourceStateTextSegment>}>}
     */
    public function build(MapDefinition $mapDefinition): array
    {
        $geolocatedObjectSummaries = $this->mapDefinitionRepository->findGeolocatedObjectSummariesOfMap($mapDefinition);
        $statusesBySourceRevision = $this->geolocationSourceStatusStore->findEach(array_column($geolocatedObjectSummaries, 'sourceRevision'));
        $now = $this->clock->now();

        $geolocatedObjectRows = [];
        foreach ($geolocatedObjectSummaries as $geolocatedObjectSummary) {
            $status = $statusesBySourceRevision[$geolocatedObjectSummary['sourceRevision']];

            $geolocatedObjectRows[] = [
                'id' => $geolocatedObjectSummary['id'],
                'name' => $geolocatedObjectSummary['name'],
                'sourceTypeLabel' => GeolocationSourceType::fromSandboxEnabled($geolocatedObjectSummary['sandboxEnabled'])->getFrenchLabel(),
                'sourceState' => $this->geolocationSourceStatusDescriber->determineState($status),
                'sourceStateSegments' => $this->geolocationSourceStatusDescriber->describeInFrenchSegments($status, $now),
            ];
        }

        return [
            'sourcesSummary' => $this->mapGeolocationSourcesSummarizer->summarizeStatuses(count($geolocatedObjectSummaries), $statusesBySourceRevision),
            'geolocatedObjectRows' => $geolocatedObjectRows,
        ];
    }
}
