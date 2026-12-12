<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\ConfigurationBackupReason;
use App\Form\Model\TimeRulesSettings;
use App\Form\TimeRulesType;
use App\Model\MapGeolocationSourcesSummary;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\MapAdministrationUrlGenerator;
use App\Service\MapScheduleStateCalculator;
use App\Service\MapScheduleStateDescriber;
use App\Service\MapTimeRulesReplacer;
use App\Service\ShadowedTimeRuleDetector;
use App\Service\TimeRuleSummaryFormatter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapTimeRulesController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;
    use RendersUnknownMapPageTrait;

    private const string STALE_PAGE_MESSAGE = 'La carte a été modifiée entre-temps. Rechargez la page pour voir ses règles horaires actuelles, puis refaites vos changements.';

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapTimeRulesReplacer $mapTimeRulesReplacer,
        private readonly ClockInterface $clock,
        private readonly TimeRuleSummaryFormatter $timeRuleSummaryFormatter,
        private readonly ShadowedTimeRuleDetector $shadowedTimeRuleDetector,
        private readonly MapScheduleStateCalculator $mapScheduleStateCalculator,
        private readonly MapScheduleStateDescriber $mapScheduleStateDescriber,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly MapSheetHeaderVariables $mapSheetHeaderVariables,
    ) {
    }

    #[Route('/admin/maps/{mapName}/time-rules', name: 'admin_map_time_rules', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(string $mapName, Request $request): Response
    {
        $mapDefinitionId = $this->mapDefinitionRepository->findMapIdByName($mapName);
        if (null === $mapDefinitionId) {
            return $this->renderUnknownMapPage();
        }

        $mapDefinition = $this->mapDefinitionRepository->find($mapDefinitionId);
        if (!$mapDefinition instanceof MapDefinition) {
            throw $this->createNotFoundException();
        }

        $timeRulesSettings = TimeRulesSettings::fromMapDefinition($mapDefinition);
        $mapSheetHeader = $this->mapSheetHeaderVariables->build($mapDefinition);

        $form = $this->createForm(TimeRulesType::class, $timeRulesSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $isSaved = null !== $timeRulesSettings->timeRulesVersion && $this->mapTimeRulesReplacer->replaceTimeRulesIfUnchanged(
                $mapDefinitionId,
                $timeRulesSettings->timeRulesVersion,
                $timeRulesSettings->toTimeRuleValues(),
                $this->clock->now(),
            );

            if ($isSaved) {
                $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

                $this->addFlash('success', sprintf('Les règles horaires de la carte « %s » ont été enregistrées.', $mapDefinition->getName()));

                return $this->redirectToRoute('admin_map_time_rules', ['mapName' => $mapName], Response::HTTP_SEE_OTHER);
            }

            $form->addError(new FormError(self::STALE_PAGE_MESSAGE));
        }

        return $this->renderTimeRulesPage($form, $mapDefinition, $timeRulesSettings, $mapSheetHeader);
    }

    /**
     * @param array{id: int, name: string, isOpen: bool, publicUrl: string|null, geolocatedObjectCount: int, timeRuleCount: int, sourcesSummary: MapGeolocationSourcesSummary} $mapSheetHeader
     */
    private function renderTimeRulesPage(FormInterface $form, MapDefinition $mapDefinition, TimeRulesSettings $timeRulesSettings, array $mapSheetHeader): Response
    {
        $ruleSummaries = [];
        $shadowedRuleKeys = [];
        $scheduleStateDescription = null;

        if (!$form->isSubmitted()) {
            $ruleSummaries = $this->summarizeRules($mapDefinition);
            $shadowedRuleKeys = $this->findShadowedRuleKeys($timeRulesSettings);
            $scheduleStateDescription = $this->describeScheduleState($mapDefinition, $ruleSummaries);
        }

        return $this->render('admin/map/time_rules.html.twig', [
            'form' => $form,
            'mapSheetHeader' => $mapSheetHeader,
            'timeZoneName' => $this->clock->now()->getTimezone()->getName(),
            'ruleSummaries' => $ruleSummaries,
            'shadowedRuleKeys' => $shadowedRuleKeys,
            'scheduleStateDescription' => $scheduleStateDescription,
        ]);
    }

    /**
     * @param array<int, string> $ruleSummaries
     */
    private function describeScheduleState(MapDefinition $mapDefinition, array $ruleSummaries): string
    {
        $now = $this->clock->now();
        $mapScheduleState = $this->mapScheduleStateCalculator->calculateForMapDefinition($mapDefinition, $now);

        return $this->mapScheduleStateDescriber->describe($mapScheduleState, array_values($ruleSummaries), $now);
    }

    /**
     * @return array<int, string>
     */
    private function summarizeRules(MapDefinition $mapDefinition): array
    {
        $ruleSummaries = [];

        foreach ($mapDefinition->getTimeRules() as $ruleKey => $timeRuleDefinition) {
            $ruleSummaries[$ruleKey] = $this->timeRuleSummaryFormatter->summarize(
                $timeRuleDefinition->getDays(),
                $timeRuleDefinition->getMode(),
                $timeRuleDefinition->getTimeSlots(),
            );
        }

        return $ruleSummaries;
    }

    /**
     * @return list<int|string>
     */
    private function findShadowedRuleKeys(TimeRulesSettings $timeRulesSettings): array
    {
        $pivotDaysOfEachRule = $timeRulesSettings->getPivotDaysOfEachRule();
        $ruleKeys = array_keys($pivotDaysOfEachRule);
        $shadowedRuleIndexes = $this->shadowedTimeRuleDetector->findShadowedRuleIndexes(array_values($pivotDaysOfEachRule));

        return array_map(static fn (int $ruleIndex): int|string => $ruleKeys[$ruleIndex], $shadowedRuleIndexes);
    }
}
