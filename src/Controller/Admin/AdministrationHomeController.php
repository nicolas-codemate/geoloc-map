<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\MapOpeningState;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\GeolocObjectsImportProposalReader;
use App\Service\MapAdministrationUrlGenerator;
use App\Service\MapGeolocationSourcesSummarizer;
use App\Service\MapPublicUrlGenerator;
use App\Service\MapScheduleStateCalculator;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationHomeController extends AbstractController
{
    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapManualClosureRepository $mapManualClosureRepository,
        private readonly MapScheduleStateCalculator $mapScheduleStateCalculator,
        private readonly ClockInterface $clock,
        private readonly MapPublicUrlGenerator $mapPublicUrlGenerator,
        private readonly MapGeolocationSourcesSummarizer $mapGeolocationSourcesSummarizer,
        private readonly MapAdministrationUrlGenerator $mapAdministrationUrlGenerator,
        private readonly GeolocObjectsImportProposalReader $geolocObjectsImportProposalReader,
    ) {
    }

    #[Route('/admin', name: 'admin_map_list', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $now = $this->clock->now();
        $openingStateByMapId = $this->determineOpeningStateByMapId($now);
        $sourceRevisionsByMapId = $this->mapDefinitionRepository->findGeolocatedObjectSourceRevisionsByMapDefinitionId();
        $mapSummaries = $this->mapDefinitionRepository->findMapSummaries();
        $sourcesSummariesByMapId = $this->mapGeolocationSourcesSummarizer->summarizeEachMap($mapSummaries, $sourceRevisionsByMapId);
        $mapListEntries = [];
        foreach ($mapSummaries as $mapSummary) {
            $mapListEntries[] = [
                'summary' => $mapSummary,
                'publicUrl' => $this->mapPublicUrlGenerator->generateOrNull($mapSummary['name']),
                'editUrl' => $this->mapAdministrationUrlGenerator->generateEditUrlOrNull($mapSummary['name']),
                'openingState' => $openingStateByMapId[$mapSummary['id']],
                'sourcesSummary' => $sourcesSummariesByMapId[$mapSummary['id']],
            ];
        }

        // Read only for an empty base: this page opens at every login, and GEOLOC_OBJECTS is read again at each call.
        $geolocObjectsImportProposal = [] === $mapSummaries ? $this->geolocObjectsImportProposalReader->read() : null;

        return $this->render('admin/map/list.html.twig', [
            'mapListEntries' => $mapListEntries,
            'scheduleComputedAt' => $now,
            'geolocObjectsImportProposal' => $geolocObjectsImportProposal,
        ]);
    }

    /**
     * @return array<int, MapOpeningState>
     */
    private function determineOpeningStateByMapId(DateTimeImmutable $now): array
    {
        $openingStateByMapId = [];
        $manualClosuresByMapName = $this->mapManualClosureRepository->findManualClosuresKeyedByMapName();

        foreach ($this->mapDefinitionRepository->findAllWithTimeRules() as $mapDefinition) {
            $mapDefinitionId = $mapDefinition->getId();
            if (null === $mapDefinitionId) {
                continue;
            }

            $openingStateByMapId[$mapDefinitionId] = $this->mapScheduleStateCalculator->determineOpeningStateForMapDefinition(
                $mapDefinition,
                $manualClosuresByMapName[$mapDefinition->getName()] ?? null,
                $now,
            );
        }

        return $openingStateByMapId;
    }
}
