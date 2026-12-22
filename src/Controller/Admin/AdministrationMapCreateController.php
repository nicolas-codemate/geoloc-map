<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Form\MapSettingsType;
use App\Form\Model\MapSettings;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackupRecorder;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapCreateController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;
    use RedirectsWithFlashTrait;

    public function __construct(
        private readonly MapManualClosureRepository $mapManualClosureRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
    ) {
    }

    #[Route('/admin/maps/new', name: 'admin_map_create', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $mapSettings = MapSettings::forNewMap();

        $form = $this->createForm(MapSettingsType::class, $mapSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $mapDefinition = $mapSettings->createMapDefinition($this->clock->now());
            $this->entityManager->persist($mapDefinition);

            try {
                $this->entityManager->wrapInTransaction(function () use ($mapDefinition): void {
                    $this->entityManager->flush();
                    $this->mapManualClosureRepository->deleteManualClosureOfMap($mapDefinition->getName());
                });
            } catch (UniqueConstraintViolationException) {
                $form->get('name')->addError(new FormError('Une carte porte déjà ce nom.'));

                return $this->render('admin/map/form.html.twig', ['form' => $form, 'mapSettings' => $mapSettings]);
            }

            $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

            return $this->redirectWithFlash(
                'success',
                sprintf('La carte « %s » a été créée. Ajoutez-lui ses objets géolocalisés.', $mapDefinition->getName()),
                'admin_map_geolocated_objects',
                ['mapName' => $mapDefinition->getName()],
            );
        }

        return $this->render('admin/map/form.html.twig', ['form' => $form, 'mapSettings' => $mapSettings]);
    }
}
