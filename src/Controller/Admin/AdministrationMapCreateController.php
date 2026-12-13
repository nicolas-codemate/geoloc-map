<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\ConfigurationBackupReason;
use App\Form\MapSettingsType;
use App\Form\Model\MapSettings;
use App\Model\MapConfig;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Validator\LastKnownPositionMaxAgeRequirements;
use App\Validator\RefreshIntervalRequirements;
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

    // Center of metropolitan France, the view the preview shows
    private const float NEW_MAP_DEFAULT_LATITUDE = 46.6;
    private const float NEW_MAP_DEFAULT_LONGITUDE = 2.4;

    public function __construct(
        private readonly MapManualClosureRepository $mapManualClosureRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
    ) {
    }

    #[Route('/admin/maps/new', name: 'admin_map_new', methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $mapSettings = new MapSettings();
        $mapSettings->defaultLatitude = self::NEW_MAP_DEFAULT_LATITUDE;
        $mapSettings->defaultLongitude = self::NEW_MAP_DEFAULT_LONGITUDE;
        $mapSettings->defaultZoomLevel = MapConfig::DEFAULT_ZOOM_LEVEL;
        $mapSettings->refreshIntervalInSeconds = intdiv(MapConfig::DEFAULT_REFRESH_INTERVAL, RefreshIntervalRequirements::MILLISECONDS_PER_SECOND);
        $mapSettings->lastKnownPositionMaxAgeInMinutes = intdiv(MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE, LastKnownPositionMaxAgeRequirements::SECONDS_PER_MINUTE);

        $form = $this->createForm(MapSettingsType::class, $mapSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $mapDefinition = new MapDefinition(
                (string) $mapSettings->name,
                (float) $mapSettings->defaultLatitude,
                (float) $mapSettings->defaultLongitude,
                (int) $mapSettings->defaultZoomLevel,
                (int) $mapSettings->getRefreshInterval(),
                (int) $mapSettings->getLastKnownPositionMaxAge(),
                $mapSettings->getCustomMessageOrNull(),
                $this->clock->now(),
            );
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
            $this->addFlash('success', sprintf('La carte « %s » a été créée. Ajoutez-lui ses objets géolocalisés.', $mapDefinition->getName()));

            return $this->redirectToRoute('admin_map_geolocated_objects', ['mapName' => $mapDefinition->getName()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('admin/map/form.html.twig', ['form' => $form, 'mapSettings' => $mapSettings]);
    }
}
