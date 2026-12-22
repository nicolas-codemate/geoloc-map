<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\MapSheetTab;
use App\Form\ExpiredFormMessage;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\MapAdministrationUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapReopenController extends AbstractController
{
    use RedirectsWithFlashTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapManualClosureRepository $mapManualClosureRepository,
    ) {
    }

    #[Route('/admin/maps/{mapName}/reopen', name: 'admin_map_reopen', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'])]
    public function __invoke(string $mapName, Request $request, #[MapQueryParameter(flags: FILTER_NULL_ON_FAILURE)] ?MapSheetTab $returnTab = null): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->getOneByName($mapName);
        $mapId = $mapDefinition->getStoredId();
        $returnTab ??= MapSheetTab::Settings;

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('admin/map/reopen.html.twig', [
                'mapId' => $mapId,
                'mapName' => $mapName,
                'returnTab' => $returnTab,
            ]);
        }

        if (!$this->isCsrfTokenValid('reopen-map-' . $mapId, $request->getPayload()->getString('_token'))) {
            return $this->redirectWithFlash('error', ExpiredFormMessage::TEXT, 'admin_map_reopen', ['mapName' => $mapName, 'returnTab' => $returnTab->value]);
        }

        $this->mapManualClosureRepository->deleteManualClosureOfMap($mapName);

        return $this->redirectWithFlash(
            'success',
            sprintf('La carte « %s » est rouverte : elle suit de nouveau ses règles horaires.', $mapName),
            $returnTab->getRouteName(),
            ['mapName' => $mapName],
        );
    }
}
