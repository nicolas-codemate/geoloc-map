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
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapReopenController extends AbstractController
{
    use RendersUnknownMapPageTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapManualClosureRepository $mapManualClosureRepository,
    ) {
    }

    #[Route('/admin/maps/{mapName}/reopen', name: 'admin_map_reopen', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(string $mapName, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->findOneBy(['name' => $mapName]);
        if (null === $mapDefinition) {
            return $this->renderUnknownMapPage();
        }

        $mapId = (int) $mapDefinition->getId();
        $returnTab = MapSheetTab::tryFrom($request->query->getString('returnTab')) ?? MapSheetTab::Settings;

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('admin/map/reopen.html.twig', [
                'mapId' => $mapId,
                'mapName' => $mapName,
                'returnTab' => $returnTab,
            ]);
        }

        if (!$this->isCsrfTokenValid('reopen-map-' . $mapId, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', ExpiredFormMessage::TEXT);

            return $this->redirectToRoute('admin_map_reopen', ['mapName' => $mapName, 'returnTab' => $returnTab->value], Response::HTTP_SEE_OTHER);
        }

        $this->mapManualClosureRepository->deleteManualClosureOfMap($mapName);

        $this->addFlash('success', sprintf('La carte « %s » est rouverte : elle suit de nouveau ses règles horaires.', $mapName));

        return $this->redirectToRoute($returnTab->getRouteName(), ['mapName' => $mapName], Response::HTTP_SEE_OTHER);
    }
}
