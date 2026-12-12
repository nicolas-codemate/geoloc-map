<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\GeolocatedObjectDefinition;
use App\Enum\ConfigurationBackupReason;
use App\Form\GeolocatedObjectType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\GeolocationSourceStatusStore;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocatedObjectEditController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly GeolocationSourceStatusStore $geolocationSourceStatusStore,
    ) {
    }

    #[Route('/admin/maps/{id}/objects/{objectId}/edit', name: 'admin_map_geolocated_object_edit', requirements: ['id' => '\d+', 'objectId' => '\d+'], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(int $id, int $objectId, Request $request): Response
    {
        try {
            $geolocatedObject = $this->mapDefinitionRepository->findGeolocatedObjectOfMap($id, $objectId);
        } catch (KeyManagementExceptionInterface|ValueNotConvertible) {
            return $this->redirectBecauseObjectIsUnreadable($id, $objectId);
        }

        if (!$geolocatedObject instanceof GeolocatedObjectDefinition) {
            throw $this->createNotFoundException();
        }

        $mapDefinition = $geolocatedObject->getMapDefinition();
        $geolocatedObjectSettings = GeolocatedObjectSettings::fromGeolocatedObjectDefinition($mapDefinition, $geolocatedObject);

        $form = $this->createForm(GeolocatedObjectType::class, $geolocatedObjectSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $nameBeforeEdit = $geolocatedObject->getName();
            $geolocatedObjectSettings->applyTo($geolocatedObject);
            $this->entityManager->flush();
            $this->geolocationSourceStatusStore->forget($mapDefinition->getName(), $nameBeforeEdit);
            $this->geolocationSourceStatusStore->forget($mapDefinition->getName(), $geolocatedObject->getName());
            $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

            $this->addFlash('success', sprintf('L\'objet « %s » a été modifié.', $geolocatedObject->getName()));

            return $this->redirectToRoute('admin_map_geolocated_objects', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/geolocated_object/form.html.twig', [
            'form' => $form,
            'mapId' => $id,
            'mapName' => $mapDefinition->getName(),
            'originalObjectName' => $geolocatedObject->getName(),
            'sourceTestUrl' => $this->generateUrl('admin_map_geolocated_object_source_test_edit', ['id' => $id, 'objectId' => $objectId]),
        ]);
    }

    private function redirectBecauseObjectIsUnreadable(int $mapId, int $objectId): Response
    {
        $geolocatedObjectSummary = $this->mapDefinitionRepository->findGeolocatedObjectSummaryOfMap($mapId, $objectId);
        if (null === $geolocatedObjectSummary) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('error', sprintf(
            'L\'objet « %s » ne peut pas être modifié : ses paramètres de requête n\'ont pas pu être déchiffrés. Vérifiez la clé de chiffrement, ou supprimez l\'objet et recréez-le.',
            $geolocatedObjectSummary['name'],
        ));

        return $this->redirectToRoute('admin_map_geolocated_objects', ['id' => $mapId], Response::HTTP_SEE_OTHER);
    }
}
