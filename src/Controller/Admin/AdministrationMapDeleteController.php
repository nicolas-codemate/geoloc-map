<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Form\ExpiredFormMessage;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\GeolocationSourceStatusStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapDeleteController extends AbstractController
{
    use NamesThePreviousStateBackupTrait;
    use RecordsConfigurationBackupAfterSaveTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly GeolocationSourceStatusStore $geolocationSourceStatusStore,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/maps/{id}/delete', name: 'admin_map_delete', requirements: ['id' => '\d+'], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(int $id, Request $request): Response
    {
        $mapSummary = $this->mapDefinitionRepository->findMapSummary($id);
        if (null === $mapSummary) {
            throw $this->createNotFoundException();
        }

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('admin/map/delete.html.twig', ['mapSummary' => $mapSummary]);
        }

        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('delete-map-' . $id, $submittedToken)) {
            $this->addFlash('error', ExpiredFormMessage::TEXT);

            return $this->redirectToRoute('admin_map_delete', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $beforeDeletionRecording = $this->configurationBackupRecorder->record(ConfigurationBackupReason::BeforeDeletion);
        $objectNamesOfTheMap = $this->mapDefinitionRepository->findGeolocatedObjectNamesOfMap($id);
        $this->mapDefinitionRepository->deleteMapDefinition($id);
        $this->geolocationSourceStatusStore->forgetEach($mapSummary['name'], $objectNamesOfTheMap);
        $this->addFlashesNamingThePreviousState(
            sprintf('La carte « %s » a été supprimée.', $mapSummary['name']),
            $beforeDeletionRecording,
        );
        $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

        return $this->redirectToRoute('admin_home', [], Response::HTTP_SEE_OTHER);
    }
}
