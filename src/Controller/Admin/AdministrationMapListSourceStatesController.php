<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\MapDefinitionRepository;
use App\Service\MapGeolocationSourcesSummarizer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapListSourceStatesController extends AbstractController
{
    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapGeolocationSourcesSummarizer $mapGeolocationSourcesSummarizer,
    ) {
    }

    #[Route('/admin/source-states', name: 'admin_source_states', methods: ['GET'], priority: 1)]
    public function __invoke(): Response
    {
        $sourcesSummariesByMapId = $this->mapGeolocationSourcesSummarizer->summarizeEachMap(
            $this->mapDefinitionRepository->findMapSummaries(),
            $this->mapDefinitionRepository->findGeolocatedObjectSourceRevisionsByMapDefinitionId(),
        );

        $response = $this->render('admin/map/_map_list_source_states_fragment.html.twig', [
            'sourcesSummariesByMapId' => $sourcesSummariesByMapId,
        ]);
        $response->headers->set(AdministrationMapSourceStatesController::FRAGMENT_MARKER_HEADER, '1');

        return $response;
    }
}
