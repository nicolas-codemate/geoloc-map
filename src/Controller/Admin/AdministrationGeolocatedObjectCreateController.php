<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\ConfigurationBackupReason;
use App\Form\GeolocatedObjectType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocatedObjectCreateController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
    ) {
    }

    #[Route('/admin/maps/{id}/objects/new', name: 'admin_map_geolocated_object_new', requirements: ['id' => '\d+'], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(int $id, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->find($id);
        if (!$mapDefinition instanceof MapDefinition) {
            throw $this->createNotFoundException();
        }

        $geolocatedObjectSettings = GeolocatedObjectSettings::forNewObject($mapDefinition);

        $form = $this->createForm(GeolocatedObjectType::class, $geolocatedObjectSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $geolocatedObject = $geolocatedObjectSettings->createGeolocatedObjectDefinition(
                $mapDefinition,
                $this->mapDefinitionRepository->findNextGeolocatedObjectPosition($mapDefinition),
            );
            $this->entityManager->persist($geolocatedObject);
            $this->entityManager->flush();
            $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

            $this->addFlash('success', sprintf('L\'objet « %s » a été ajouté à la carte « %s ».', $geolocatedObject->getName(), $mapDefinition->getName()));

            return $this->redirectToRoute('admin_map_geolocated_objects', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/geolocated_object/form.html.twig', [
            'form' => $form,
            'mapId' => $id,
            'mapName' => $mapDefinition->getName(),
            'originalObjectName' => null,
            'sourceTestUrl' => $this->generateUrl('admin_map_geolocated_object_source_test_new', ['id' => $id]),
        ]);
    }
}
