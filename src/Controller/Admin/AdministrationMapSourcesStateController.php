<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\MapDefinitionRepository;
use App\Service\MapAdministrationUrlGenerator;
use App\Service\MapGeolocationSourcesSummarizer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapSourcesStateController extends AbstractController
{
    use RendersUnknownMapPageTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapGeolocationSourcesSummarizer $mapGeolocationSourcesSummarizer,
    ) {
    }

    #[Route('/admin/maps/{mapName}/sources-state', name: 'admin_map_sources_state', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET'], priority: 1)]
    public function __invoke(string $mapName): Response
    {
        $mapSummary = $this->mapDefinitionRepository->findMapSummaryByName($mapName);
        if (null === $mapSummary) {
            return $this->renderUnknownMapPage();
        }

        $sourcesSummary = $this->mapGeolocationSourcesSummarizer->summarize(
            $this->mapDefinitionRepository->findGeolocatedObjectSourceRevisionsOfMap($mapSummary['id']),
        );

        $response = $this->render('admin/map/_sources_state_badge.html.twig', [
            'mapId' => $mapSummary['id'],
            'sourcesSummary' => $sourcesSummary,
            'isPrefixed' => true,
        ]);
        $response->headers->set(AdministrationMapSourceStatesController::FRAGMENT_MARKER_HEADER, '1');

        return $response;
    }
}
