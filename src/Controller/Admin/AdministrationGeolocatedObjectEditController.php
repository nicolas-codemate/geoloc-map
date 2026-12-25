<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\GeolocatedObjectDefinition;
use App\Enum\ConfigurationBackupReason;
use App\Form\GeolocatedObjectType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\MapAdministrationUrlGenerator;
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
    use RedirectsWithFlashTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
    ) {
    }

    #[Route('/admin/maps/{mapName}/objects/{objectId}/edit', name: 'admin_map_geolocated_object_edit', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT, 'objectId' => '\d+'], methods: ['GET', 'POST'])]
    public function __invoke(string $mapName, int $objectId, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->getOneByName($mapName);

        try {
            $geolocatedObject = $this->mapDefinitionRepository->findGeolocatedObjectOfMap($mapDefinition->getStoredId(), $objectId);
        } catch (KeyManagementExceptionInterface|ValueNotConvertible) {
            return $this->redirectBecauseObjectIsUnreadable($mapDefinition->getStoredId(), $mapName, $objectId);
        }

        if (!$geolocatedObject instanceof GeolocatedObjectDefinition) {
            throw $this->createNotFoundException();
        }

        $geolocatedObjectSettings = GeolocatedObjectSettings::fromGeolocatedObjectDefinition($mapDefinition, $geolocatedObject);

        $form = $this->createForm(GeolocatedObjectType::class, $geolocatedObjectSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $geolocatedObjectSettings->applyTo($geolocatedObject);
            $this->entityManager->flush();
            $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

            return $this->redirectWithFlash('success', sprintf('L\'objet « %s » a été modifié.', $geolocatedObject->getName()), 'admin_map_geolocated_objects', ['mapName' => $mapName]);
        }

        return $this->render('admin/geolocated_object/form.html.twig', [
            'form' => $form,
            'mapName' => $mapDefinition->getName(),
            'originalObjectName' => $geolocatedObject->getName(),
            'sourceTestUrl' => $this->generateUrl('admin_map_geolocated_object_source_test_edit', ['mapName' => $mapName, 'objectId' => $objectId]),
        ]);
    }

    private function redirectBecauseObjectIsUnreadable(int $mapDefinitionId, string $mapName, int $objectId): Response
    {
        $geolocatedObjectSummary = $this->mapDefinitionRepository->findGeolocatedObjectSummaryOfMap($mapDefinitionId, $objectId);
        if (null === $geolocatedObjectSummary) {
            throw $this->createNotFoundException();
        }

        return $this->redirectWithFlash(
            'error',
            sprintf(
                'L\'objet « %s » ne peut pas être modifié : ses paramètres de requête n\'ont pas pu être déchiffrés. Vérifiez la clé de chiffrement, ou supprimez l\'objet et recréez-le.',
                $geolocatedObjectSummary['name'],
            ),
            'admin_map_geolocated_objects',
            ['mapName' => $mapName],
        );
    }
}
