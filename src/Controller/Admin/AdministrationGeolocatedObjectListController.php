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

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapSheetHeaderBuilder $mapSheetHeaderBuilder,
        private readonly GeolocatedObjectSourceStateVariables $geolocatedObjectSourceStateVariables,
    ) {
    }

    #[Route('/admin/maps/{mapName}/objects', name: 'admin_map_geolocated_objects', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET'])]
    public function __invoke(string $mapName): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->getOneByName($mapName);

        $sourceStateVariables = $this->geolocatedObjectSourceStateVariables->build($mapDefinition);

        return $this->render('admin/geolocated_object/list.html.twig', [
            'mapSheetHeader' => $this->mapSheetHeaderBuilder->build($mapDefinition, $sourceStateVariables['sourcesSummary']),
            'geolocatedObjectRows' => $sourceStateVariables['geolocatedObjectRows'],
        ]);
    }
}
