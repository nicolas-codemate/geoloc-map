<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\ConfigurationBackupReason;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapDeleteController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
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
            $this->addFlash('error', 'La suppression a été refusée : le formulaire a expiré. Recommencez.');

            return $this->redirectToRoute('admin_map_delete', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $this->mapDefinitionRepository->deleteMapDefinition($id);
        $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);
        $this->addFlash('success', sprintf('La carte « %s » a été supprimée.', $mapSummary['name']));

        return $this->redirectToRoute('admin_home', [], Response::HTTP_SEE_OTHER);
    }
}
