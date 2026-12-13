<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapManualClosure;
use App\Enum\MapSheetTab;
use App\Form\ExpiredFormMessage;
use App\Model\ManualClosureReopeningReading;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\ManualClosureReopeningReader;
use App\Service\MapAdministrationUrlGenerator;
use App\Service\MapScheduleStateDescriber;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapCloseController extends AbstractController
{
    use RendersUnknownMapPageTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapManualClosureRepository $mapManualClosureRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly ManualClosureReopeningReader $manualClosureReopeningReader,
        private readonly MapScheduleStateDescriber $mapScheduleStateDescriber,
    ) {
    }

    #[Route('/admin/maps/{mapName}/close', name: 'admin_map_close', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(string $mapName, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->findOneBy(['name' => $mapName]);
        if (null === $mapDefinition) {
            return $this->renderUnknownMapPage();
        }

        $mapId = (int) $mapDefinition->getId();
        $returnTab = MapSheetTab::tryFrom($request->query->getString('returnTab')) ?? MapSheetTab::Settings;

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->renderClosePage($mapId, $mapName, $returnTab, '', '', null);
        }

        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('close-map-' . $mapId, $payload->getString('_token'))) {
            $this->addFlash('error', ExpiredFormMessage::TEXT);

            return $this->redirectToRoute('admin_map_close', ['mapName' => $mapName, 'returnTab' => $returnTab->value], Response::HTTP_SEE_OTHER);
        }

        $typedDate = $payload->getString(ManualClosureReopeningReading::DATE_FIELD_NAME);
        $typedTime = $payload->getString(ManualClosureReopeningReading::TIME_FIELD_NAME);
        $now = $this->clock->now();
        $reopeningReading = $this->manualClosureReopeningReader->read($typedDate, $typedTime, $now);
        if ($reopeningReading->isRefused()) {
            return $this->renderClosePage($mapId, $mapName, $returnTab, $typedDate, $typedTime, $reopeningReading);
        }

        $this->storeManualClosure($mapName, $now, $reopeningReading->reopensAt);

        $this->addFlash('success', sprintf(
            'La carte « %s » est fermée %s.',
            $mapName,
            $this->mapScheduleStateDescriber->describeManualClosureEnd($reopeningReading->reopensAt, $now),
        ));

        return $this->redirectToRoute($returnTab->getRouteName(), ['mapName' => $mapName], Response::HTTP_SEE_OTHER);
    }

    private function storeManualClosure(string $mapName, DateTimeImmutable $closedAt, ?DateTimeImmutable $reopensAt): void
    {
        $storedManualClosure = $this->mapManualClosureRepository->find($mapName);
        if (null === $storedManualClosure) {
            $this->entityManager->persist(new MapManualClosure($mapName, $closedAt, $reopensAt));
        } else {
            $storedManualClosure->closeAgain($closedAt, $reopensAt);
        }

        $this->entityManager->flush();
    }

    private function renderClosePage(int $mapId, string $mapName, MapSheetTab $returnTab, string $typedDate, string $typedTime, ?ManualClosureReopeningReading $refusedReading): Response
    {
        $response = new Response(status: null === $refusedReading ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);

        return $this->render('admin/map/close.html.twig', [
            'mapId' => $mapId,
            'mapName' => $mapName,
            'returnTab' => $returnTab,
            'typedDate' => $typedDate,
            'typedTime' => $typedTime,
            'refusal' => $refusedReading,
        ], $response);
    }
}
