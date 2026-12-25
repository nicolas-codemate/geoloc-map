<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\ConfigurationBackupReason;
use App\Form\Model\TimeRulesSettings;
use App\Form\TimeRulesType;
use App\Model\ManualClosure;
use App\Model\MapSheetHeader;
use App\Model\TimeRuleContainer;
use App\Model\TimeRulesWeekNavigation;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\DayScheduleFormatter;
use App\Service\MapAdministrationUrlGenerator;
use App\Service\MapScheduleStateCalculator;
use App\Service\MapScheduleStateDescriber;
use App\Service\MapTimeRulesReplacer;
use App\Service\ShadowedTimeRuleDetector;
use App\Service\TimeRuleSummaryFormatter;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapTimeRulesController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;
    use RedirectsWithFlashTrait;

    private const int DAYS_IN_GRID = 7;

    private const int MAXIMUM_PARTICULAR_DAY_LINES = 10;

    private const string SHOWN_WEEK_QUERY_PARAMETER = 'week';

    private const string STALE_PAGE_MESSAGE = 'La carte a été modifiée entre-temps. Rechargez la page pour voir ses règles horaires actuelles, puis refaites vos changements.';

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly MapManualClosureRepository $mapManualClosureRepository,
        private readonly MapTimeRulesReplacer $mapTimeRulesReplacer,
        private readonly ClockInterface $clock,
        private readonly TimeRuleSummaryFormatter $timeRuleSummaryFormatter,
        private readonly ShadowedTimeRuleDetector $shadowedTimeRuleDetector,
        private readonly MapScheduleStateCalculator $mapScheduleStateCalculator,
        private readonly MapScheduleStateDescriber $mapScheduleStateDescriber,
        private readonly DayScheduleFormatter $dayScheduleFormatter,
        private readonly ConfigurationBackupRecorder $configurationBackupRecorder,
        private readonly MapSheetHeaderBuilder $mapSheetHeaderBuilder,
    ) {
    }

    #[Route('/admin/maps/{mapName}/time-rules', name: 'admin_map_time_rules', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'])]
    public function __invoke(
        string $mapName,
        Request $request,
        #[MapQueryParameter(name: self::SHOWN_WEEK_QUERY_PARAMETER, flags: FILTER_NULL_ON_FAILURE)] ?string $requestedWeek = null,
    ): Response {
        $mapDefinition = $this->mapDefinitionRepository->getOneByName($mapName);

        $timeRulesSettings = TimeRulesSettings::fromMapDefinition($mapDefinition);
        $manualClosure = $this->mapManualClosureRepository->findManualClosureByMapName($mapDefinition->getName());
        $timeRuleContainer = $this->mapScheduleStateCalculator->buildTimeRuleContainer($mapDefinition);
        $mapSheetHeader = $this->mapSheetHeaderBuilder->buildWithOpeningState(
            $mapDefinition,
            $this->mapScheduleStateCalculator->determineOpeningState($timeRuleContainer, $manualClosure, $this->clock->now()),
        );

        $form = $this->createForm(TimeRulesType::class, $timeRulesSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $isSaved = $timeRulesSettings->displayedMapId === $mapSheetHeader->id
                && null !== $timeRulesSettings->timeRulesVersion
                && $this->mapTimeRulesReplacer->replaceTimeRulesIfUnchanged(
                    $mapSheetHeader->id,
                    $timeRulesSettings->timeRulesVersion,
                    $timeRulesSettings->toTimeRuleValues(),
                    $this->clock->now(),
                );

            if ($isSaved) {
                $this->recordConfigurationBackupAfterSave(ConfigurationBackupReason::Modification);

                return $this->redirectWithFlash(
                    'success',
                    sprintf('Les règles horaires de la carte « %s » ont été enregistrées.', $mapDefinition->getName()),
                    'admin_map_time_rules',
                    ['mapName' => $mapName],
                );
            }

            $form->addError(new FormError(self::STALE_PAGE_MESSAGE));
        }

        return $this->renderTimeRulesPage($form, $mapDefinition, $timeRuleContainer, $timeRulesSettings, $mapSheetHeader, $manualClosure, $requestedWeek ?? '');
    }

    private function renderTimeRulesPage(FormInterface $form, MapDefinition $mapDefinition, TimeRuleContainer $timeRuleContainer, TimeRulesSettings $timeRulesSettings, MapSheetHeader $mapSheetHeader, ?ManualClosure $manualClosure, string $requestedWeek): Response
    {
        $ruleSummaries = [];
        $shadowedRuleKeys = [];
        $scheduleStateDescription = null;
        $upcomingDays = [];
        $particularDayLines = [];
        $manualClosureEndDescription = null;
        $weekNavigation = null;

        if (!$form->isSubmitted()) {
            $now = $this->clock->now();
            $ruleSummaries = $this->summarizeRules($mapDefinition);
            $shadowedRuleKeys = $this->findShadowedRuleKeys($timeRulesSettings);
            $scheduleStateDescription = $this->describeScheduleState($mapDefinition->getName(), $timeRuleContainer, $manualClosure, $ruleSummaries, $now);
            $weekNavigation = TimeRulesWeekNavigation::forRequestedDay($requestedWeek, $now);
            $upcomingDays = $this->dayScheduleFormatter->buildGridDays(
                $this->mapScheduleStateCalculator->calculateDaySchedules($timeRuleContainer, $weekNavigation->mondayOfShownWeek, self::DAYS_IN_GRID),
            );
            $particularDayLines = $this->dayScheduleFormatter->buildParticularDayLines(
                $this->mapScheduleStateCalculator->calculateParticularDaySchedules($timeRuleContainer, $now, self::MAXIMUM_PARTICULAR_DAY_LINES),
            );
            $manualClosureEndDescription = $this->describeManualClosureEnd($manualClosure, $now);
        }

        return $this->render('admin/map/time_rules.html.twig', [
            'form' => $form,
            'mapSheetHeader' => $mapSheetHeader,
            'timeZoneName' => $this->clock->now()->getTimezone()->getName(),
            'ruleSummaries' => $ruleSummaries,
            'shadowedRuleKeys' => $shadowedRuleKeys,
            'scheduleStateDescription' => $scheduleStateDescription,
            'upcomingDays' => $upcomingDays,
            'particularDayLines' => $particularDayLines,
            'manualClosureEndDescription' => $manualClosureEndDescription,
            'weekNavigation' => $weekNavigation,
            'shownWeekQueryParameter' => self::SHOWN_WEEK_QUERY_PARAMETER,
        ]);
    }

    /**
     * @param array<int, string> $ruleSummaries
     */
    private function describeScheduleState(string $mapName, TimeRuleContainer $timeRuleContainer, ?ManualClosure $manualClosure, array $ruleSummaries, DateTimeImmutable $now): string
    {
        $mapScheduleState = $this->mapScheduleStateCalculator->calculate($mapName, $timeRuleContainer, $manualClosure, $now);

        return $this->mapScheduleStateDescriber->describe($mapScheduleState, array_values($ruleSummaries), $now);
    }

    private function describeManualClosureEnd(?ManualClosure $manualClosure, DateTimeImmutable $now): ?string
    {
        if (null === $manualClosure || !$manualClosure->isActiveAt($now)) {
            return null;
        }

        return $this->mapScheduleStateDescriber->describeManualClosureEnd($manualClosure->reopensAt, $now);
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
