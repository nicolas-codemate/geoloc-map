<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\MapOpeningState;
use App\Model\MapGeolocationSourcesSummary;
use App\Model\MapSheetHeader;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\MapGeolocationSourcesSummarizer;
use App\Service\MapPublicUrlGenerator;
use App\Service\MapScheduleStateCalculator;
use Symfony\Component\Clock\ClockInterface;

final readonly class MapSheetHeaderBuilder
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private MapManualClosureRepository $mapManualClosureRepository,
        private MapScheduleStateCalculator $mapScheduleStateCalculator,
        private MapPublicUrlGenerator $mapPublicUrlGenerator,
        private ClockInterface $clock,
        private MapGeolocationSourcesSummarizer $mapGeolocationSourcesSummarizer,
    ) {
    }

    /**
     * @param MapGeolocationSourcesSummary|null $sourcesSummary already built by a page that read the source states of the objects; read here otherwise
     */
    public function build(MapDefinition $mapDefinition, ?MapGeolocationSourcesSummary $sourcesSummary = null): MapSheetHeader
    {
        $openingState = $this->mapScheduleStateCalculator->determineOpeningStateForMapDefinition(
            $mapDefinition,
            $this->mapManualClosureRepository->findManualClosureByMapName($mapDefinition->getName()),
            $this->clock->now(),
        );

        return $this->buildWithOpeningState($mapDefinition, $openingState, $sourcesSummary);
    }

    /**
     * For a page that already determined the opening state of the map.
     */
    public function buildWithOpeningState(MapDefinition $mapDefinition, MapOpeningState $openingState, ?MapGeolocationSourcesSummary $sourcesSummary = null): MapSheetHeader
    {
        $mapSummary = $this->mapDefinitionRepository->getMapSummary($mapDefinition->getStoredId());

        $sourcesSummary ??= $this->mapGeolocationSourcesSummarizer->summarize(
            $this->mapDefinitionRepository->findGeolocatedObjectSourceRevisionsOfMap($mapSummary['id']),
        );

        return new MapSheetHeader(
            id: $mapSummary['id'],
            name: $mapSummary['name'],
            openingState: $openingState,
            publicUrl: $this->mapPublicUrlGenerator->generateOrNull($mapSummary['name']),
            geolocatedObjectCount: $mapSummary['geolocatedObjectCount'],
            timeRuleCount: $mapSummary['timeRuleCount'],
            sourcesSummary: $sourcesSummary,
        );
    }
}
