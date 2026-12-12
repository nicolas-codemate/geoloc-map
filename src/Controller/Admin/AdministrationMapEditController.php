<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\ConfigurationBackupReason;
use App\Form\MapSettingsType;
use App\Form\Model\MapSettings;
use App\Model\MapGeolocationSourcesSummary;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\GeolocationSourceStatusStore;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapEditController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly MapSheetHeaderVariables $mapSheetHeaderVariables,
        private readonly GeolocationSourceStatusStore $geolocationSourceStatusStore,
    ) {
    }

    #[Route('/admin/maps/{id}/edit', name: 'admin_map_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(int $id, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->find($id);
        if (!$mapDefinition instanceof MapDefinition) {
            throw $this->createNotFoundException();
        }

        $mapSettings = MapSettings::fromMapDefinition($mapDefinition);
        $mapSheetHeader = $this->mapSheetHeaderVariables->build($mapDefinition);

        $form = $this->createForm(MapSettingsType::class, $mapSettings, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $nameBeforeEdit = $mapDefinition->getName();
            $mapDefinition->updateSettings(
                (string) $mapSettings->name,
                (float) $mapSettings->defaultLatitude,
                (float) $mapSettings->defaultLongitude,
                (int) $mapSettings->defaultZoomLevel,
                (int) $mapSettings->getRefreshInterval(),
                (int) $mapSettings->getLastKnownPositionMaxAge(),
                $mapSettings->getCustomMessageOrNull(),
                $this->clock->now(),
            );

            try {
                $this->entityManager->flush();
            } catch (UniqueConstraintViolationException) {
                $form->get('name')->addError(new FormError('Une carte porte déjà ce nom.'));

                return $this->renderMapForm($form, $mapSettings, $mapSheetHeader);
            }

            if ($nameBeforeEdit !== $mapDefinition->getName()) {
                $this->forgetSourceStatusesOfTheObjects($mapDefinition, $nameBeforeEdit);
            }
            $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);
            $this->addFlash('success', sprintf('La carte « %s » a été modifiée.', $mapDefinition->getName()));

            return $this->redirectToRoute('admin_map_edit', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->renderMapForm($form, $mapSettings, $mapSheetHeader);
    }

    private function forgetSourceStatusesOfTheObjects(MapDefinition $renamedMapDefinition, string $nameBeforeEdit): void
    {
        $objectNames = array_column($this->mapDefinitionRepository->findGeolocatedObjectSummariesOfMap($renamedMapDefinition), 'name');

        $this->geolocationSourceStatusStore->forgetEach($nameBeforeEdit, $objectNames);
        $this->geolocationSourceStatusStore->forgetEach($renamedMapDefinition->getName(), $objectNames);
    }

    /**
     * @param array{id: int, name: string, isOpen: bool, publicUrl: string|null, geolocatedObjectCount: int, timeRuleCount: int, sourcesSummary: MapGeolocationSourcesSummary} $mapSheetHeader
     */
    private function renderMapForm(FormInterface $form, MapSettings $mapSettings, array $mapSheetHeader): Response
    {
        return $this->render('admin/map/form.html.twig', [
            'form' => $form,
            'mapSettings' => $mapSettings,
            'mapSheetHeader' => $mapSheetHeader,
        ]);
    }
}
