<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\MapDefinitionRepository;
use App\Service\MapScheduleStateCalculator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class AdministrationHomeController extends AbstractController
{
    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapScheduleStateCalculator $mapScheduleStateCalculator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/admin', name: 'admin_home', priority: 1)]
    public function __invoke(): Response
    {
        $isOpenByMapId = $this->determineIsOpenByMapId();
        $mapListEntries = [];
        foreach ($this->mapDefinitionRepository->findMapSummaries() as $mapSummary) {
            $mapListEntries[] = [
                'summary' => $mapSummary,
                'publicUrl' => $this->generatePublicUrlOrNull($mapSummary['name']),
                'isOpen' => $isOpenByMapId[$mapSummary['id']],
            ];
        }

        return $this->render('admin/map/list.html.twig', ['mapListEntries' => $mapListEntries]);
    }

    /**
     * @return array<int, bool>
     */
    private function determineIsOpenByMapId(): array
    {
        $now = $this->clock->now();
        $isOpenByMapId = [];

        foreach ($this->mapDefinitionRepository->findAllWithTimeRules() as $mapDefinition) {
            $mapDefinitionId = $mapDefinition->getId();
            if (null === $mapDefinitionId) {
                continue;
            }

            $isOpenByMapId[$mapDefinitionId] = $this->mapScheduleStateCalculator->calculateForMapDefinition($mapDefinition, $now)->isOpen;
        }

        return $isOpenByMapId;
    }

    /**
     * A name imported from the configuration can be one the public route refuses (for example one containing "/").
     */
    private function generatePublicUrlOrNull(string $mapName): ?string
    {
        try {
            return $this->generateUrl('map', ['mapName' => $mapName], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (InvalidParameterException) {
            return null;
        }
    }
}
