<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\MapOpeningState;
use App\Model\ManualClosure;
use App\Model\MapGeolocationSourcesSummary;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\MapGeolocationSourcesSummarizer;
use App\Service\MapPublicUrlGenerator;
use App\Service\MapScheduleStateCalculator;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The header shared by the settings, objects and time rules pages of one map.
 */
final readonly class MapSheetHeaderVariables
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
     * Reads the saved name, so a refused rename keeps showing the current public address.
     *
     * @param MapGeolocationSourcesSummary|null $sourcesSummary already built by a page that read the source states of the objects; read here otherwise
     *
     * @return array{id: int, name: string, openingState: MapOpeningState, publicUrl: string|null, geolocatedObjectCount: int, timeRuleCount: int, sourcesSummary: MapGeolocationSourcesSummary}
     */
    public function build(MapDefinition $mapDefinition, ?MapGeolocationSourcesSummary $sourcesSummary = null): array
    {
        return $this->buildWithManualClosure(
            $mapDefinition,
            $this->mapManualClosureRepository->findManualClosureByMapName($mapDefinition->getName()),
            $sourcesSummary,
        );
    }

    /**
     * For a page that already read the manual closure of the map.
     *
     * @return array{id: int, name: string, openingState: MapOpeningState, publicUrl: string|null, geolocatedObjectCount: int, timeRuleCount: int, sourcesSummary: MapGeolocationSourcesSummary}
     */
    public function buildWithManualClosure(MapDefinition $mapDefinition, ?ManualClosure $manualClosure, ?MapGeolocationSourcesSummary $sourcesSummary = null): array
    {
        $mapDefinitionId = $mapDefinition->getId();
        $mapSummary = null === $mapDefinitionId ? null : $this->mapDefinitionRepository->findMapSummary($mapDefinitionId);
        if (null === $mapSummary) {
            throw new NotFoundHttpException();
        }

        $sourcesSummary ??= $this->mapGeolocationSourcesSummarizer->summarize(
            $mapSummary['name'],
            $this->mapDefinitionRepository->findGeolocatedObjectNamesOfMap($mapSummary['id']),
        );

        return [
            'id' => $mapSummary['id'],
            'name' => $mapSummary['name'],
            'openingState' => $this->mapScheduleStateCalculator->determineOpeningStateForMapDefinition(
                $mapDefinition,
                $manualClosure,
                $this->clock->now(),
            ),
            'publicUrl' => $this->mapPublicUrlGenerator->generateOrNull($mapSummary['name']),
            'geolocatedObjectCount' => $mapSummary['geolocatedObjectCount'],
            'timeRuleCount' => $mapSummary['timeRuleCount'],
            'sourcesSummary' => $sourcesSummary,
        ];
    }
}
