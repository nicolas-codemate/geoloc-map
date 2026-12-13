<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Form\ExpiredFormMessage;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\GeolocationSourceStatusStore;
use App\Service\MapAdministrationUrlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapDeleteController extends AbstractController
{
    use NamesThePreviousStateBackupTrait;
    use RecordsConfigurationBackupAfterSaveTrait;
    use RendersUnknownMapPageTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapManualClosureRepository $mapManualClosureRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly GeolocationSourceStatusStore $geolocationSourceStatusStore,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/maps/{mapName}/delete', name: 'admin_map_delete', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(string $mapName, Request $request): Response
    {
        $mapSummary = $this->mapDefinitionRepository->findMapSummaryByName($mapName);
        if (null === $mapSummary) {
            return $this->renderUnknownMapPage();
        }

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('admin/map/delete.html.twig', ['mapSummary' => $mapSummary]);
        }

        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('delete-map-' . $mapSummary['id'], $submittedToken)) {
            $this->addFlash('error', ExpiredFormMessage::TEXT);

            return $this->redirectToRoute('admin_map_delete', ['mapName' => $mapName], Response::HTTP_SEE_OTHER);
        }

        $beforeDeletionRecording = $this->configurationBackupRecorder->record(ConfigurationBackupReason::BeforeDeletion);
        $objectNamesOfTheMap = $this->mapDefinitionRepository->findGeolocatedObjectNamesOfMap($mapSummary['id']);
        $this->entityManager->wrapInTransaction(function () use ($mapSummary): void {
            $this->mapDefinitionRepository->deleteMapDefinition($mapSummary['id']);
            $this->mapManualClosureRepository->deleteManualClosureOfMap($mapSummary['name']);
        });
        $this->geolocationSourceStatusStore->forgetEach($mapSummary['name'], $objectNamesOfTheMap);
        $this->addFlashesNamingThePreviousState(
            sprintf('La carte « %s » a été supprimée.', $mapSummary['name']),
            $beforeDeletionRecording,
        );
        $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

        return $this->redirectToRoute('admin_home', [], Response::HTTP_SEE_OTHER);
    }
}
