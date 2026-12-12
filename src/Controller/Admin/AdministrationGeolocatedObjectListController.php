<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\GeolocationSourceState;
use App\Enum\GeolocationSourceType;
use App\Model\GeolocationSourceStatus;
use App\Repository\MapDefinitionRepository;
use App\Service\GeolocationSourceStatusDescriber;
use App\Service\GeolocationSourceStatusStore;
use App\Service\MapAdministrationUrlGenerator;
use App\Service\MapGeolocationSourcesSummarizer;
use DateTimeInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationGeolocatedObjectListController extends AbstractController
{
    use RendersUnknownMapPageTrait;

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapSheetHeaderVariables $mapSheetHeaderVariables,
        private readonly GeolocationSourceStatusStore $geolocationSourceStatusStore,
        private readonly GeolocationSourceStatusDescriber $geolocationSourceStatusDescriber,
        private readonly ClockInterface $clock,
        private readonly MapGeolocationSourcesSummarizer $mapGeolocationSourcesSummarizer,
    ) {
    }

    #[Route('/admin/maps/{mapName}/objects', name: 'admin_map_geolocated_objects', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET'], priority: 1)]
    public function __invoke(string $mapName): Response
    {
        $mapDefinitionId = $this->mapDefinitionRepository->findMapIdByName($mapName);
        if (null === $mapDefinitionId) {
            return $this->renderUnknownMapPage();
        }

        $mapDefinition = $this->mapDefinitionRepository->find($mapDefinitionId);
        if (!$mapDefinition instanceof MapDefinition) {
            throw $this->createNotFoundException();
        }

        $geolocatedObjectSummaries = $this->mapDefinitionRepository->findGeolocatedObjectSummariesOfMap($mapDefinition);
        $statusesByObjectName = $this->geolocationSourceStatusStore->findEach($mapDefinition->getName(), array_column($geolocatedObjectSummaries, 'name'));
        $sourcesSummary = $this->mapGeolocationSourcesSummarizer->summarizeStatuses(count($geolocatedObjectSummaries), $statusesByObjectName);

        return $this->render('admin/geolocated_object/list.html.twig', [
            'mapSheetHeader' => $this->mapSheetHeaderVariables->build($mapDefinition, $sourcesSummary),
            'geolocatedObjectRows' => $this->buildGeolocatedObjectRows($geolocatedObjectSummaries, $statusesByObjectName),
        ]);
    }

    /**
     * @param list<array{id: int, position: int, name: string, sandboxEnabled: bool}> $geolocatedObjectSummaries
     * @param array<string, ?GeolocationSourceStatus> $statusesByObjectName
     *
     * @return list<array{id: int, name: string, sourceTypeLabel: string, sourceState: GeolocationSourceState, sourceStateText: string, lastReceivedAt: string|null}>
     */
    private function buildGeolocatedObjectRows(array $geolocatedObjectSummaries, array $statusesByObjectName): array
    {
        $now = $this->clock->now();

        $geolocatedObjectRows = [];
        foreach ($geolocatedObjectSummaries as $geolocatedObjectSummary) {
            $status = $statusesByObjectName[$geolocatedObjectSummary['name']];
            $sourceState = $this->geolocationSourceStatusDescriber->determineState($status);
            $lastReceivedAt = GeolocationSourceState::Receiving === $sourceState ? $status?->lastReceivedPosition?->dateTime : null;

            $geolocatedObjectRows[] = [
                'id' => $geolocatedObjectSummary['id'],
                'name' => $geolocatedObjectSummary['name'],
                'sourceTypeLabel' => GeolocationSourceType::fromSandboxEnabled($geolocatedObjectSummary['sandboxEnabled'])->getFrenchLabel(),
                'sourceState' => $sourceState,
                'sourceStateText' => $this->geolocationSourceStatusDescriber->describeInFrench($status, $now),
                'lastReceivedAt' => $lastReceivedAt?->format(DateTimeInterface::ATOM),
            ];
        }

        return $geolocatedObjectRows;
    }
}
