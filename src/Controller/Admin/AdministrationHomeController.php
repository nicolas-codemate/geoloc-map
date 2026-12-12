<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\MapDefinitionRepository;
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
        private readonly MapScheduleStateCalculator $mapScheduleStateCalculator,
        private readonly ClockInterface $clock,
        private readonly MapPublicUrlGenerator $mapPublicUrlGenerator,
        private readonly MapGeolocationSourcesSummarizer $mapGeolocationSourcesSummarizer,
        private readonly MapAdministrationUrlGenerator $mapAdministrationUrlGenerator,
    ) {
    }

    #[Route('/admin', name: 'admin_home', priority: 1)]
    public function __invoke(): Response
    {
        $now = $this->clock->now();
        $isOpenByMapId = $this->determineIsOpenByMapId($now);
        $objectNamesByMapId = $this->mapDefinitionRepository->findGeolocatedObjectNamesByMapDefinitionId();
        $mapSummaries = $this->mapDefinitionRepository->findMapSummaries();
        $sourcesSummariesByMapId = $this->mapGeolocationSourcesSummarizer->summarizeEachMap($mapSummaries, $objectNamesByMapId);
        $mapListEntries = [];
        foreach ($mapSummaries as $mapSummary) {
            $mapListEntries[] = [
                'summary' => $mapSummary,
                'publicUrl' => $this->mapPublicUrlGenerator->generateOrNull($mapSummary['name']),
                'editUrl' => $this->mapAdministrationUrlGenerator->generateEditUrlOrNull($mapSummary['name']),
                'isOpen' => $isOpenByMapId[$mapSummary['id']],
                'sourcesSummary' => $sourcesSummariesByMapId[$mapSummary['id']],
            ];
        }

        return $this->render('admin/map/list.html.twig', [
            'mapListEntries' => $mapListEntries,
            'scheduleComputedAt' => $now,
        ]);
    }

    /**
     * @return array<int, bool>
     */
    private function determineIsOpenByMapId(DateTimeImmutable $now): array
    {
        $isOpenByMapId = [];

        foreach ($this->mapDefinitionRepository->findAllWithTimeRules() as $mapDefinition) {
            $mapDefinitionId = $mapDefinition->getId();
            if (null === $mapDefinitionId) {
                continue;
            }

            $isOpenByMapId[$mapDefinitionId] = $this->mapScheduleStateCalculator->isOpenForMapDefinition($mapDefinition, $now);
        }

        return $isOpenByMapId;
    }
}
