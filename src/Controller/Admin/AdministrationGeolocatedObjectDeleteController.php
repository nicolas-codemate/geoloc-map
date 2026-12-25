<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Form\ExpiredFormMessage;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\MapAdministrationUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocatedObjectDeleteController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;
    use RedirectsWithFlashTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
    ) {
    }

    #[Route('/admin/maps/{mapName}/objects/{objectId}/delete', name: 'admin_map_geolocated_object_delete', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT, 'objectId' => '\d+'], methods: ['GET', 'POST'])]
    public function __invoke(string $mapName, int $objectId, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->getOneByName($mapName);

        $geolocatedObjectSummary = $this->mapDefinitionRepository->findGeolocatedObjectSummaryOfMap($mapDefinition->getStoredId(), $objectId);
        if (null === $geolocatedObjectSummary) {
            throw $this->createNotFoundException();
        }

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('admin/geolocated_object/delete.html.twig', [
                'mapName' => $mapName,
                'geolocatedObjectSummary' => $geolocatedObjectSummary,
            ]);
        }

        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('delete-geolocated-object-' . $objectId, $submittedToken)) {
            return $this->redirectWithFlash('error', ExpiredFormMessage::TEXT, 'admin_map_geolocated_object_delete', ['mapName' => $mapName, 'objectId' => $objectId]);
        }

        $this->mapDefinitionRepository->deleteGeolocatedObjectOfMap($mapDefinition->getStoredId(), $objectId);
        $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

        return $this->redirectWithFlash(
            'success',
            sprintf('L\'objet « %s » a été supprimé de la carte « %s ».', $geolocatedObjectSummary['name'], $mapDefinition->getName()),
            'admin_map_geolocated_objects',
            ['mapName' => $mapName],
        );
    }
}
