<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Repository\MapDefinitionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocatedObjectListController extends AbstractController
{
    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapSheetHeaderVariables $mapSheetHeaderVariables,
    ) {
    }

    #[Route('/admin/maps/{id}/objects', name: 'admin_map_geolocated_objects', requirements: ['id' => '\d+'], methods: ['GET'], priority: 1)]
    public function __invoke(int $id): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->find($id);
        if (!$mapDefinition instanceof MapDefinition) {
            throw $this->createNotFoundException();
        }

        return $this->render('admin/geolocated_object/list.html.twig', [
            'mapSheetHeader' => $this->mapSheetHeaderVariables->build($mapDefinition),
            'geolocatedObjectSummaries' => $this->mapDefinitionRepository->findGeolocatedObjectSummariesOfMap($mapDefinition),
        ]);
    }
}
