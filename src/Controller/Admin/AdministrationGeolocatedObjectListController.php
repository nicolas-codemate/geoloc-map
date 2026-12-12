<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\MapDefinitionRepository;
use App\Service\MapAdministrationUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocatedObjectListController extends AbstractController
{
    use RendersUnknownMapPageTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapSheetHeaderVariables $mapSheetHeaderVariables,
        private readonly GeolocatedObjectSourceStateVariables $geolocatedObjectSourceStateVariables,
    ) {
    }

    #[Route('/admin/maps/{mapName}/objects', name: 'admin_map_geolocated_objects', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET'], priority: 1)]
    public function __invoke(string $mapName): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->findOneBy(['name' => $mapName]);
        if (null === $mapDefinition) {
            return $this->renderUnknownMapPage();
        }

        $sourceStateVariables = $this->geolocatedObjectSourceStateVariables->build($mapDefinition);

        return $this->render('admin/geolocated_object/list.html.twig', [
            'mapSheetHeader' => $this->mapSheetHeaderVariables->build($mapDefinition, $sourceStateVariables['sourcesSummary']),
            'geolocatedObjectRows' => $sourceStateVariables['geolocatedObjectRows'],
        ]);
    }
}
