<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Form\ExpiredFormMessage;
use App\Exception\UnknownMapException;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackupRecorder;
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
    use RedirectsWithFlashTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapManualClosureRepository $mapManualClosureRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin/maps/{mapName}/delete', name: 'admin_map_delete', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'])]
    public function __invoke(string $mapName, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->getOneByName($mapName);
        $mapId = $mapDefinition->getStoredId();

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('admin/map/delete.html.twig', [
                'mapSummary' => $this->mapDefinitionRepository->findMapSummary($mapId) ?? throw new UnknownMapException(),
            ]);
        }

        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('delete-map-' . $mapId, $submittedToken)) {
            return $this->redirectWithFlash('error', ExpiredFormMessage::TEXT, 'admin_map_delete', ['mapName' => $mapName]);
        }

        $beforeDeletionRecordingResult = $this->configurationBackupRecorder->record(ConfigurationBackupReason::BeforeDeletion);
        $this->entityManager->wrapInTransaction(function () use ($mapId, $mapName): void {
            $this->mapDefinitionRepository->deleteMapDefinition($mapId);
            $this->mapManualClosureRepository->deleteManualClosureOfMap($mapName);
        });
        $this->addFlashesNamingThePreviousState(
            sprintf('La carte « %s » a été supprimée.', $mapName),
            $beforeDeletionRecordingResult,
        );
        $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

        return $this->redirectToRoute('admin_map_list', [], Response::HTTP_SEE_OTHER);
    }
}
