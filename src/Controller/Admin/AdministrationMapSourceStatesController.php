<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\MapDefinitionRepository;
use App\Service\MapAdministrationUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapSourceStatesController extends AbstractController
{
    use RendersUnknownMapPageTrait;

    public const string FRAGMENT_MARKER_HEADER = 'X-Source-States-Fragment';

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly GeolocatedObjectSourceStateVariables $geolocatedObjectSourceStateVariables,
    ) {
    }

    #[Route('/admin/maps/{mapName}/source-states', name: 'admin_map_source_states', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET'], priority: 1)]
    public function __invoke(string $mapName): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->findOneBy(['name' => $mapName]);
        if (null === $mapDefinition) {
            return $this->renderUnknownMapPage();
        }

        $sourceStateVariables = $this->geolocatedObjectSourceStateVariables->build($mapDefinition);

        $response = $this->render('admin/map/_source_states_fragment.html.twig', [
            'mapId' => $mapDefinition->getId() ?? throw $this->createNotFoundException(),
            'sourcesSummary' => $sourceStateVariables['sourcesSummary'],
            'geolocatedObjectRows' => $sourceStateVariables['geolocatedObjectRows'],
        ]);
        $response->headers->set(self::FRAGMENT_MARKER_HEADER, '1');

        return $response;
    }
}
