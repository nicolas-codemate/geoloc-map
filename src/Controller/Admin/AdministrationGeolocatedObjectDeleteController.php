<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Form\ExpiredFormMessage;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\GeolocationSourceStatusStore;
use App\Service\MapAdministrationUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocatedObjectDeleteController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;
    use RendersUnknownMapPageTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly GeolocationSourceStatusStore $geolocationSourceStatusStore,
    ) {
    }

    #[Route('/admin/maps/{mapName}/objects/{objectId}/delete', name: 'admin_map_geolocated_object_delete', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT, 'objectId' => '\d+'], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(string $mapName, int $objectId, Request $request): Response
    {
        $mapDefinitionId = $this->mapDefinitionRepository->findMapIdByName($mapName);
        if (null === $mapDefinitionId) {
            return $this->renderUnknownMapPage();
        }

        $mapSummary = $this->mapDefinitionRepository->findMapSummary($mapDefinitionId);
        $geolocatedObjectSummary = $this->mapDefinitionRepository->findGeolocatedObjectSummaryOfMap($mapDefinitionId, $objectId);
        if (null === $mapSummary || null === $geolocatedObjectSummary) {
            throw $this->createNotFoundException();
        }

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('admin/geolocated_object/delete.html.twig', [
                'mapSummary' => $mapSummary,
                'geolocatedObjectSummary' => $geolocatedObjectSummary,
            ]);
        }

        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('delete-geolocated-object-' . $objectId, $submittedToken)) {
            $this->addFlash('error', ExpiredFormMessage::TEXT);

            return $this->redirectToRoute('admin_map_geolocated_object_delete', ['mapName' => $mapName, 'objectId' => $objectId], Response::HTTP_SEE_OTHER);
        }

        $this->mapDefinitionRepository->deleteGeolocatedObjectOfMap($mapDefinitionId, $objectId);
        $this->geolocationSourceStatusStore->forget($mapSummary['name'], $geolocatedObjectSummary['name']);
        $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);
        $this->addFlash('success', sprintf('L\'objet « %s » a été supprimé de la carte « %s ».', $geolocatedObjectSummary['name'], $mapSummary['name']));

        return $this->redirectToRoute('admin_map_geolocated_objects', ['mapName' => $mapName], Response::HTTP_SEE_OTHER);
    }
}
