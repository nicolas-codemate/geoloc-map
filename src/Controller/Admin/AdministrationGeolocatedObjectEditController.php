<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Form\GeolocatedObjectType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocatedObjectEditController extends AbstractController
{
    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/admin/maps/{id}/objects/{objectId}/edit', name: 'admin_map_geolocated_object_edit', requirements: ['id' => '\d+', 'objectId' => '\d+'], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(int $id, int $objectId, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->find($id);
        if (!$mapDefinition instanceof MapDefinition) {
            throw $this->createNotFoundException();
        }

        try {
            $geolocatedObject = $this->mapDefinitionRepository->findGeolocatedObjectOfMap($id, $objectId);
        } catch (KeyManagementExceptionInterface|ValueNotConvertible) {
            return $this->redirectBecauseObjectIsUnreadable($id, $objectId);
        }

        if (!$geolocatedObject instanceof GeolocatedObjectDefinition) {
            throw $this->createNotFoundException();
        }

        $geolocatedObjectSettings = GeolocatedObjectSettings::fromGeolocatedObjectDefinition($mapDefinition, $geolocatedObject);
        $originalObjectName = $geolocatedObject->getName();

        $form = $this->createForm(GeolocatedObjectType::class, $geolocatedObjectSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $geolocatedObject->updateSource(
                (string) $geolocatedObjectSettings->name,
                $geolocatedObjectSettings->getUrlOrNull(),
                $geolocatedObjectSettings->toQueryParameterValues($geolocatedObject->getQueryParameters()),
                $geolocatedObjectSettings->getLatitudeJsonPathOrNull(),
                $geolocatedObjectSettings->getLongitudeJsonPathOrNull(),
                $geolocatedObjectSettings->isSandboxEnabled(),
            );
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('L\'objet « %s » a été modifié.', $geolocatedObject->getName()));

            return $this->redirectToRoute('admin_map_edit', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/geolocated_object/form.html.twig', [
            'form' => $form,
            'mapId' => $id,
            'mapName' => $mapDefinition->getName(),
            'originalObjectName' => $originalObjectName,
        ]);
    }

    private function redirectBecauseObjectIsUnreadable(int $mapId, int $objectId): Response
    {
        $geolocatedObjectSummary = $this->mapDefinitionRepository->findGeolocatedObjectSummaryOfMap($mapId, $objectId);
        if (null === $geolocatedObjectSummary) {
            throw $this->createNotFoundException();
        }

        $this->addFlash('error', sprintf(
            'L\'objet « %s » ne peut pas être modifié : ses paramètres de requête n\'ont pas pu être déchiffrés. Vérifiez la clé de chiffrement, ou supprimez l\'objet et recréez-le.',
            $geolocatedObjectSummary['name'],
        ));

        return $this->redirectToRoute('admin_map_edit', ['id' => $mapId], Response::HTTP_SEE_OTHER);
    }
}
