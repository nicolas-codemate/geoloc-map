<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Form\MapSettingsType;
use App\Form\Model\MapSettings;
use App\Model\MapSheetHeader;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\MapAdministrationUrlGenerator;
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
    use RedirectsWithFlashTrait;

    private const string STALE_PAGE_MESSAGE = 'La carte a été modifiée entre-temps. Rechargez la page pour voir ses réglages actuels, puis refaites vos changements.';

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapManualClosureRepository $mapManualClosureRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly MapSheetHeaderBuilder $mapSheetHeaderBuilder,
    ) {
    }

    #[Route('/admin/maps/{mapName}/edit', name: 'admin_map_edit', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'])]
    public function __invoke(string $mapName, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->getOneByName($mapName);

        $mapSettings = MapSettings::fromMapDefinition($mapDefinition);
        $mapSheetHeader = $this->mapSheetHeaderBuilder->build($mapDefinition);

        $form = $this->createForm(MapSettingsType::class, $mapSettings, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($mapSettings->displayedMapId !== $mapDefinition->getStoredId()) {
                $form->addError(new FormError(self::STALE_PAGE_MESSAGE));

                return $this->renderMapForm($form, $mapSettings, $mapSheetHeader);
            }

            $nameBeforeEdit = $mapDefinition->getName();
            $mapSettings->applyTo($mapDefinition, $this->clock->now());

            try {
                $this->entityManager->wrapInTransaction(function () use ($nameBeforeEdit, $mapDefinition): void {
                    $this->entityManager->flush();
                    if ($nameBeforeEdit !== $mapDefinition->getName()) {
                        $this->mapManualClosureRepository->moveManualClosureToMapName($nameBeforeEdit, $mapDefinition->getName());
                    }
                });
            } catch (UniqueConstraintViolationException) {
                $form->get('name')->addError(new FormError('Une carte porte déjà ce nom.'));

                return $this->renderMapForm($form, $mapSettings, $mapSheetHeader);
            }

            $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

            return $this->redirectWithFlash('success', sprintf('La carte « %s » a été modifiée.', $mapDefinition->getName()), 'admin_map_edit', ['mapName' => $mapDefinition->getName()]);
        }

        return $this->renderMapForm($form, $mapSettings, $mapSheetHeader);
    }

    private function renderMapForm(FormInterface $form, MapSettings $mapSettings, MapSheetHeader $mapSheetHeader): Response
    {
        return $this->render('admin/map/form.html.twig', [
            'form' => $form,
            'mapSettings' => $mapSettings,
            'mapSheetHeader' => $mapSheetHeader,
        ]);
    }
}
