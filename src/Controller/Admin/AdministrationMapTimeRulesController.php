<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\MapDefinition;
use App\Enum\ConfigurationBackupReason;
use App\Enum\MapOpeningState;
use App\Enum\Weekday;
use App\Form\Model\TimeRulesSettings;
use App\Form\TimeRulesType;
use App\Model\ManualClosure;
use App\Model\MapGeolocationSourcesSummary;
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
use Symfony\Component\Routing\Attribute\Route;

class AdministrationMapTimeRulesController extends AbstractController
{
    use RecordsConfigurationBackupAfterSaveTrait;
    use RendersUnknownMapPageTrait;

    private const int DAYS_IN_GRID = 7;

    private const int MAXIMUM_PARTICULAR_DAY_LINES = 10;

    private const int MAXIMUM_WEEKS_FROM_CURRENT_WEEK = 52;

    private const string SHOWN_WEEK_QUERY_PARAMETER = 'week';

    private const string SHOWN_WEEK_DATE_FORMAT = 'Y-m-d';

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
        private readonly MapSheetHeaderVariables $mapSheetHeaderVariables,
    ) {
    }

    #[Route('/admin/maps/{mapName}/time-rules', name: 'admin_map_time_rules', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(string $mapName, Request $request): Response
    {
        $mapDefinition = $this->mapDefinitionRepository->findOneBy(['name' => $mapName]);
        if (null === $mapDefinition) {
            return $this->renderUnknownMapPage();
        }

        $timeRulesSettings = TimeRulesSettings::fromMapDefinition($mapDefinition);
        $manualClosure = $this->mapManualClosureRepository->findManualClosureByMapName($mapDefinition->getName());
        $mapSheetHeader = $this->mapSheetHeaderVariables->buildWithManualClosure($mapDefinition, $manualClosure);

        $form = $this->createForm(TimeRulesType::class, $timeRulesSettings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $isSaved = null !== $timeRulesSettings->timeRulesVersion && $this->mapTimeRulesReplacer->replaceTimeRulesIfUnchanged(
                $mapSheetHeader['id'],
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

        return $this->renderTimeRulesPage($form, $mapDefinition, $timeRulesSettings, $mapSheetHeader, $manualClosure, $request);
    }

    /**
     * @param array{id: int, name: string, openingState: MapOpeningState, publicUrl: string|null, geolocatedObjectCount: int, timeRuleCount: int, sourcesSummary: MapGeolocationSourcesSummary} $mapSheetHeader
     */
    private function renderTimeRulesPage(FormInterface $form, MapDefinition $mapDefinition, TimeRulesSettings $timeRulesSettings, array $mapSheetHeader, ?ManualClosure $manualClosure, Request $request): Response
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
            $scheduleStateDescription = $this->describeScheduleState($mapDefinition, $manualClosure, $ruleSummaries, $now);
            $mondayOfCurrentWeek = $this->findMondayOfCurrentWeek($now);
            $mondayOfShownWeek = $this->findMondayOfRequestedWeek($request, $mondayOfCurrentWeek) ?? $mondayOfCurrentWeek;
            $upcomingDays = $this->dayScheduleFormatter->buildGridDays(
                $this->mapScheduleStateCalculator->calculateDaySchedules($mapDefinition, $mondayOfShownWeek, self::DAYS_IN_GRID),
            );
            $weekNavigation = $this->buildWeekNavigation($mondayOfShownWeek, $mondayOfCurrentWeek);
            $particularDayLines = $this->dayScheduleFormatter->buildParticularDayLines(
                $this->mapScheduleStateCalculator->calculateParticularDaySchedules($mapDefinition, $now, self::MAXIMUM_PARTICULAR_DAY_LINES),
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
    private function describeScheduleState(MapDefinition $mapDefinition, ?ManualClosure $manualClosure, array $ruleSummaries, DateTimeImmutable $now): string
    {
        $mapScheduleState = $this->mapScheduleStateCalculator->calculateForMapDefinition($mapDefinition, $manualClosure, $now);

        return $this->mapScheduleStateDescriber->describe($mapScheduleState, array_values($ruleSummaries), $now);
    }

    private function findMondayOfCurrentWeek(DateTimeImmutable $now): DateTimeImmutable
    {
        $dayInShownWeek = match (Weekday::from($now->format('l'))) {
            Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday, Weekday::Saturday => $now,
            // On Sunday only today is left in the current week: the grid already shows the next one.
            Weekday::Sunday => $now->modify('+1 day'),
        };

        return $dayInShownWeek->modify('monday this week')->setTime(0, 0);
    }

    /**
     * A date that is not a real day, or that falls outside the weeks the grid may show, gives no week.
     */
    private function findMondayOfRequestedWeek(Request $request, DateTimeImmutable $mondayOfCurrentWeek): ?DateTimeImmutable
    {
        $requestedDate = $request->query->getString(self::SHOWN_WEEK_QUERY_PARAMETER);
        $requestedDay = DateTimeImmutable::createFromFormat('!' . self::SHOWN_WEEK_DATE_FORMAT, $requestedDate, $mondayOfCurrentWeek->getTimezone());
        if (false === $requestedDay || $requestedDay->format(self::SHOWN_WEEK_DATE_FORMAT) !== $requestedDate) {
            return null;
        }

        $mondayOfRequestedWeek = $requestedDay->modify('monday this week');
        [$earliestMonday, $latestMonday] = $this->findMondaysOfShowableWeekLimits($mondayOfCurrentWeek);
        if ($mondayOfRequestedWeek < $earliestMonday || $mondayOfRequestedWeek > $latestMonday) {
            return null;
        }

        return $mondayOfRequestedWeek;
    }

    /**
     * @return array{DateTimeImmutable, DateTimeImmutable}
     */
    private function findMondaysOfShowableWeekLimits(DateTimeImmutable $mondayOfCurrentWeek): array
    {
        return [
            $mondayOfCurrentWeek->modify(sprintf('-%d weeks', self::MAXIMUM_WEEKS_FROM_CURRENT_WEEK)),
            $mondayOfCurrentWeek->modify(sprintf('+%d weeks', self::MAXIMUM_WEEKS_FROM_CURRENT_WEEK)),
        ];
    }

    /**
     * @return array{shownMonday: string, previousMonday: string|null, nextMonday: string|null, isCurrentWeek: bool, earliestDay: string, latestDay: string}
     */
    private function buildWeekNavigation(DateTimeImmutable $mondayOfShownWeek, DateTimeImmutable $mondayOfCurrentWeek): array
    {
        [$earliestMonday, $latestMonday] = $this->findMondaysOfShowableWeekLimits($mondayOfCurrentWeek);
        $previousMonday = $mondayOfShownWeek->modify('-1 week');
        $nextMonday = $mondayOfShownWeek->modify('+1 week');

        return [
            'shownMonday' => $mondayOfShownWeek->format(self::SHOWN_WEEK_DATE_FORMAT),
            'previousMonday' => $previousMonday < $earliestMonday ? null : $previousMonday->format(self::SHOWN_WEEK_DATE_FORMAT),
            'nextMonday' => $nextMonday > $latestMonday ? null : $nextMonday->format(self::SHOWN_WEEK_DATE_FORMAT),
            'isCurrentWeek' => $mondayOfShownWeek == $mondayOfCurrentWeek,
            'earliestDay' => $earliestMonday->format(self::SHOWN_WEEK_DATE_FORMAT),
            'latestDay' => $latestMonday->modify('+6 days')->format(self::SHOWN_WEEK_DATE_FORMAT),
        ];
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
