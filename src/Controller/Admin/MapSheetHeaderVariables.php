<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Repository\MapDefinitionRepository;
use App\Service\MapPublicUrlGenerator;
use App\Service\MapScheduleStateCalculator;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The header shared by the settings, objects and time rules pages of one map.
 */
final readonly class MapSheetHeaderVariables
{
    public function __construct(
        private MapDefinitionRepository $mapDefinitionRepository,
        private MapScheduleStateCalculator $mapScheduleStateCalculator,
        private MapPublicUrlGenerator $mapPublicUrlGenerator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Reads the saved name, so a refused rename keeps showing the current public address.
     *
     * @return array{id: int, name: string, isOpen: bool, publicUrl: string|null, geolocatedObjectCount: int, timeRuleCount: int}
     */
    public function build(MapDefinition $mapDefinition): array
    {
        $mapDefinitionId = $mapDefinition->getId();
        $mapSummary = null === $mapDefinitionId ? null : $this->mapDefinitionRepository->findMapSummary($mapDefinitionId);
        if (null === $mapSummary) {
            throw new NotFoundHttpException();
        }

        return [
            'id' => $mapSummary['id'],
            'name' => $mapSummary['name'],
            'isOpen' => $this->mapScheduleStateCalculator->isOpenForMapDefinition($mapDefinition, $this->clock->now()),
            'publicUrl' => $this->mapPublicUrlGenerator->generateOrNull($mapSummary['name']),
            'geolocatedObjectCount' => $mapSummary['geolocatedObjectCount'],
            'timeRuleCount' => $mapSummary['timeRuleCount'],
        ];
    }
}
