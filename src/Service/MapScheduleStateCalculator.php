<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Enum\MapOpeningState;
use App\Enum\ScheduleChangeDirection;
use App\Model\DayMatcher;
use App\Model\DaySchedule;
use App\Model\DayScheduleCalculationContext;
use App\Model\ManualClosure;
use App\Model\MapScheduleChange;
use App\Model\MapScheduleState;
use App\Model\TimeRuleContainer;
use App\Model\WallClockInterval;
use App\Model\WallClockIntervalList;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * @phpstan-type RememberedNextChangeSearch array{searchedAtTimestamp: int, validUntilTimestamp: int, nextChangeTimestamp: ?int, nextChangeDirection: ?ScheduleChangeDirection}
 */
final readonly class MapScheduleStateCalculator
{
    private const string START_OF_DAY = '00:00';

    private const int LAST_DAY_OFFSET_TO_SCAN = 366;

    private const string NEXT_SCHEDULE_CHANGE_CACHE_KEY_PREFIX = 'geoloc_next_schedule_change_';

    private const int NEXT_SCHEDULE_CHANGE_SEARCH_RETRY_IN_SECONDS = 60;

    public function __construct(
        private MapConfigBuilder $mapConfigBuilder,
        private MapDefinitionConverter $mapDefinitionConverter,
        private FrenchHolidayCalculator $frenchHolidayCalculator,
        #[Target('geolocated_objects')]
        private CacheItemPoolInterface $geolocatedObjectsCache,
    ) {
    }

    public function buildTimeRuleContainer(MapDefinition $mapDefinition): TimeRuleContainer
    {
        $pivotMapConfiguration = $this->mapDefinitionConverter->toPivot($mapDefinition, []);

        return $this->mapConfigBuilder->buildTimeRuleContainer($pivotMapConfiguration['time_ranges'], $mapDefinition->getName());
    }

    /**
     * For a page that shows no schedule: the rules are not even built while a manual closure is active.
     */
    public function determineOpeningStateForMapDefinition(MapDefinition $mapDefinition, ?ManualClosure $manualClosure, DateTimeImmutable $now): MapOpeningState
    {
        if (null !== $manualClosure && $manualClosure->isActiveAt($now)) {
            return MapOpeningState::ClosedManually;
        }

        return $this->determineOpeningState($this->buildTimeRuleContainer($mapDefinition), $manualClosure, $now);
    }

    public function determineOpeningState(TimeRuleContainer $timeRuleContainer, ?ManualClosure $manualClosure, DateTimeImmutable $now): MapOpeningState
    {
        if (null !== $manualClosure && $manualClosure->isActiveAt($now)) {
            return MapOpeningState::ClosedManually;
        }

        return $this->isOpen($timeRuleContainer, $now)
            ? MapOpeningState::OpenByTimeRules
            : MapOpeningState::ClosedByTimeRules;
    }

    public function isOpen(TimeRuleContainer $timeRuleContainer, DateTimeImmutable $now): bool
    {
        return $timeRuleContainer->matches(DatePoint::createFromInterface($this->moveToNamedTimeZone($now)));
    }

    /**
     * The next change is searched within one year after $now.
     */
    public function calculate(string $mapName, TimeRuleContainer $timeRuleContainer, ?ManualClosure $manualClosure, DateTimeImmutable $now): MapScheduleState
    {
        if (null !== $manualClosure && $manualClosure->isActiveAt($now)) {
            return MapScheduleState::closedManually($manualClosure);
        }

        $now = $this->moveToNamedTimeZone($now);
        $nowPoint = DatePoint::createFromInterface($now);
        $isOpen = $timeRuleContainer->matches($nowPoint);

        if ([] === $timeRuleContainer->getTimeRules()) {
            return MapScheduleState::withoutTimeRule($isOpen);
        }

        $decidingRulePosition = $timeRuleContainer->findDecidingRulePosition($nowPoint);
        $nextChange = $this->findRememberedNextChange($mapName, $timeRuleContainer, $isOpen, $now);

        if (null === $decidingRulePosition) {
            return MapScheduleState::withoutApplicableTimeRule($isOpen, $nextChange);
        }

        return MapScheduleState::decidedByTimeRule($isOpen, $decidingRulePosition, $nextChange);
    }

    /**
     * The next change is searched within one year after $now.
     */
    public function calculateNextChange(string $mapName, TimeRuleContainer $timeRuleContainer, DateTimeImmutable $now): ?MapScheduleChange
    {
        $now = $this->moveToNamedTimeZone($now);

        return $this->findRememberedNextChange($mapName, $timeRuleContainer, $this->isOpen($timeRuleContainer, $now), $now);
    }

    /**
     * The search walks up to a year of days, so its result is shared by every call until it may change. Each map has
     * its own entry: two maps with the same rules may be asked at different instants, a closed map at its reopening.
     */
    private function findRememberedNextChange(
        string $mapName,
        TimeRuleContainer $timeRuleContainer,
        bool $isOpen,
        DateTimeImmutable $now,
    ): ?MapScheduleChange {
        $timeRulesFingerprint = hash('xxh128', serialize([$mapName, $now->getTimezone()->getName(), array_values($timeRuleContainer->getTimeRules())]));
        $nextChangeItem = $this->geolocatedObjectsCache->getItem(self::NEXT_SCHEDULE_CHANGE_CACHE_KEY_PREFIX . $timeRulesFingerprint);
        $earlierSearch = $nextChangeItem->isHit() ? $nextChangeItem->get() : null;
        if ($this->isEarlierSearchValidAt($earlierSearch, $isOpen, $now)) {
            return $this->rebuildRememberedNextChange($earlierSearch, $now->getTimezone());
        }

        $nextChange = $this->findNextChange($timeRuleContainer, $isOpen, $now);
        // The state stays the same until the change found; without one, the year searched moves on with time.
        $validUntil = $nextChange->changeAt ?? $now->modify(sprintf('+%d seconds', self::NEXT_SCHEDULE_CHANGE_SEARCH_RETRY_IN_SECONDS));
        // Timestamps, not dates: the pool would read back 02:16+02:00 on 25/10/2026 as 02:16+01:00, one hour later.
        $this->geolocatedObjectsCache->save(
            $nextChangeItem
                ->set([
                    'searchedAtTimestamp' => $now->getTimestamp(),
                    'validUntilTimestamp' => $validUntil->getTimestamp(),
                    'nextChangeTimestamp' => $nextChange?->changeAt->getTimestamp(),
                    'nextChangeDirection' => $nextChange?->direction,
                ])
                ->expiresAt($validUntil)
        );

        return $nextChange;
    }

    /**
     * An entry written by the administration for an open map holds a closing, which never answers a closed map.
     *
     * @phpstan-assert-if-true RememberedNextChangeSearch $earlierSearch
     */
    private function isEarlierSearchValidAt(mixed $earlierSearch, bool $isOpen, DateTimeImmutable $now): bool
    {
        if (!is_array($earlierSearch)
            || !is_int($earlierSearch['searchedAtTimestamp'] ?? null)
            || !is_int($earlierSearch['validUntilTimestamp'] ?? null)
            || !array_key_exists('nextChangeTimestamp', $earlierSearch)
            || !array_key_exists('nextChangeDirection', $earlierSearch)
        ) {
            return false;
        }

        $nowTimestamp = $now->getTimestamp();
        if ($nowTimestamp < $earlierSearch['searchedAtTimestamp'] || $nowTimestamp >= $earlierSearch['validUntilTimestamp']) {
            return false;
        }

        $nextChangeTimestamp = $earlierSearch['nextChangeTimestamp'];
        $nextChangeDirection = $earlierSearch['nextChangeDirection'];
        if (null === $nextChangeTimestamp && null === $nextChangeDirection) {
            return true;
        }

        return is_int($nextChangeTimestamp) && $this->findDirectionOfTheNextChange($isOpen) === $nextChangeDirection;
    }

    /**
     * @param RememberedNextChangeSearch $earlierSearch
     */
    private function rebuildRememberedNextChange(array $earlierSearch, DateTimeZone $timeZone): ?MapScheduleChange
    {
        if (null === $earlierSearch['nextChangeTimestamp'] || null === $earlierSearch['nextChangeDirection']) {
            return null;
        }

        return new MapScheduleChange(
            new DateTimeImmutable('@' . $earlierSearch['nextChangeTimestamp'])->setTimezone($timeZone),
            $earlierSearch['nextChangeDirection'],
        );
    }

    private function findDirectionOfTheNextChange(bool $isOpen): ScheduleChangeDirection
    {
        return $isOpen ? ScheduleChangeDirection::Closing : ScheduleChangeDirection::Opening;
    }

    /**
     * The rules are wall clock times of a named zone: a bare UTC offset does not tell when the clocks change.
     */
    private function moveToNamedTimeZone(DateTimeImmutable $instant): DateTimeImmutable
    {
        if (false !== $instant->getTimezone()->getLocation()) {
            return $instant;
        }

        return $instant->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }

    /**
     * The schedules of the $numberOfDays calendar days starting with the day of $now, from the time rules only:
     * an active manual closure is ignored.
     *
     * @return list<DaySchedule>
     */
    public function calculateDaySchedules(TimeRuleContainer $timeRuleContainer, DateTimeImmutable $now, int $numberOfDays): array
    {
        $context = $this->prepareCalculation($timeRuleContainer, $now, "+{$numberOfDays} days");

        $daySchedules = [];
        for ($dayOffset = 0; $dayOffset < $numberOfDays; ++$dayOffset) {
            $startOfDay = $this->findStartOfDay($context, $context->firstCalendarDay->modify("+{$dayOffset} days"));
            $daySchedules[] = $this->calculateDaySchedule($context, $startOfDay, $this->findParticularDayName($timeRuleContainer, $startOfDay));
        }

        return $daySchedules;
    }

    /**
     * The days of the year starting with the day of $now that a rule cites by a date or a holiday, from the time rules
     * only: an active manual closure is ignored.
     *
     * @return list<DaySchedule>
     */
    public function calculateParticularDaySchedules(TimeRuleContainer $timeRuleContainer, DateTimeImmutable $now, int $maximumCount): array
    {
        if (!$this->citesAParticularDay($timeRuleContainer)) {
            return [];
        }

        $context = $this->prepareCalculation($timeRuleContainer, $now, '+1 year');
        $dayAfterLastCalendarDay = $context->firstCalendarDay->modify('+1 year');

        $particularDaySchedules = [];
        for ($calendarDay = $context->firstCalendarDay; $calendarDay < $dayAfterLastCalendarDay; $calendarDay = $calendarDay->modify('+1 day')) {
            if (count($particularDaySchedules) >= $maximumCount) {
                break;
            }

            $startOfDay = $this->findStartOfDay($context, $calendarDay);
            $particularDayName = $this->findParticularDayName($timeRuleContainer, $startOfDay);
            if (null === $particularDayName) {
                continue;
            }

            $particularDaySchedules[] = $this->calculateDaySchedule($context, $startOfDay, $particularDayName);
        }

        return $particularDaySchedules;
    }

    private function prepareCalculation(TimeRuleContainer $timeRuleContainer, DateTimeImmutable $now, string $calculatedPeriodLength): DayScheduleCalculationContext
    {
        $now = $this->moveToNamedTimeZone($now);
        $timeZone = $now->getTimezone();
        [$utcOffsets, $clockChanges] = WallClockTimeResolver::collectUtcOffsetsAndClockChanges($timeZone, $now->getTimestamp(), $now->modify($calculatedPeriodLength)->getTimestamp());

        return new DayScheduleCalculationContext(
            $timeRuleContainer,
            $utcOffsets,
            $clockChanges,
            $timeZone,
            new DateTimeImmutable($now->format('Y-m-d'), new DateTimeZone('UTC')),
        );
    }

    private function citesAParticularDay(TimeRuleContainer $timeRuleContainer): bool
    {
        foreach ($timeRuleContainer->getTimeRules() as $timeRule) {
            foreach ($timeRule->getDayMatchers() as $dayMatcher) {
                if (null !== $dayMatcher->getType()->getParticularDayNamingRank()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param DateTimeImmutable $calendarDay midnight UTC of the calendar date
     */
    private function findStartOfDay(DayScheduleCalculationContext $context, DateTimeImmutable $calendarDay): DateTimeImmutable
    {
        return $this->buildSortedCandidates($context, $calendarDay->format('Y-m-d'), [self::START_OF_DAY])[0];
    }

    private function calculateDaySchedule(DayScheduleCalculationContext $context, DateTimeImmutable $startOfDay, ?string $particularDayName): DaySchedule
    {
        $startOfDayPoint = DatePoint::createFromInterface($startOfDay);

        return new DaySchedule(
            $startOfDay,
            $this->calculateWallClockIntervals($context, $startOfDayPoint),
            $context->timeRuleContainer->findDecidingRulePosition($startOfDayPoint),
            $particularDayName,
        );
    }

    /**
     * @return list<WallClockInterval>
     */
    private function calculateWallClockIntervals(DayScheduleCalculationContext $context, DatePoint $startOfDay): array
    {
        $calendarDate = $startOfDay->format('Y-m-d');
        $wallClockIntervalList = new WallClockIntervalList($this->listOpenWallClockIntervals($context->timeRuleContainer, $startOfDay));

        foreach ($context->clockChanges as $clockChange) {
            $skippedMinutes = WallClockTimeResolver::findSkippedMinutesOnCalendarDate($clockChange, $calendarDate);
            if (null !== $skippedMinutes) {
                $wallClockIntervalList = $wallClockIntervalList->applySkippedMinutes($skippedMinutes);
            }
        }

        return $wallClockIntervalList->wallClockIntervals;
    }

    /**
     * @return list<WallClockInterval>
     */
    private function listOpenWallClockIntervals(TimeRuleContainer $timeRuleContainer, DatePoint $startOfDay): array
    {
        if ([] === $timeRuleContainer->getTimeRules()) {
            return [WallClockInterval::wholeDay()];
        }

        return $timeRuleContainer->findDecidingTimeRule($startOfDay)?->listOpenWallClockIntervals() ?? [];
    }

    private function findParticularDayName(TimeRuleContainer $timeRuleContainer, DateTimeImmutable $startOfDay): ?string
    {
        $dayPoint = DatePoint::createFromInterface($startOfDay);

        return $this->findParticularDayMatcher($timeRuleContainer, $dayPoint)?->nameParticularDay($dayPoint, $this->frenchHolidayCalculator);
    }

    private function findParticularDayMatcher(TimeRuleContainer $timeRuleContainer, DatePoint $startOfDay): ?DayMatcher
    {
        $particularDayMatcher = null;
        $lowestNamingRank = null;

        foreach ($timeRuleContainer->getTimeRules() as $timeRule) {
            foreach ($timeRule->getDayMatchers() as $dayMatcher) {
                $namingRank = $dayMatcher->getType()->getParticularDayNamingRank();
                if (null === $namingRank || !$dayMatcher->matches($startOfDay, $this->frenchHolidayCalculator)) {
                    continue;
                }

                if (null === $lowestNamingRank || $namingRank < $lowestNamingRank) {
                    $particularDayMatcher = $dayMatcher;
                    $lowestNamingRank = $namingRank;
                }
            }
        }

        return $particularDayMatcher;
    }

    private function findNextChange(TimeRuleContainer $timeRuleContainer, bool $isOpen, DateTimeImmutable $now): ?MapScheduleChange
    {
        $context = $this->prepareCalculation($timeRuleContainer, $now, '+1 year');
        $candidateTimesOfDay = $this->collectCandidateTimesOfDay($timeRuleContainer);
        $searchEnd = $now->modify('+1 year');

        for ($dayOffset = 0; $dayOffset <= self::LAST_DAY_OFFSET_TO_SCAN; ++$dayOffset) {
            $calendarDate = $context->firstCalendarDay->modify("+{$dayOffset} days")->format('Y-m-d');
            $candidates = $this->buildSortedCandidates($context, $calendarDate, $candidateTimesOfDay);

            foreach ($candidates as $candidate) {
                if ($candidate <= $now) {
                    continue;
                }

                if ($candidate > $searchEnd) {
                    return null;
                }

                if ($timeRuleContainer->matches(DatePoint::createFromInterface($candidate)) !== $isOpen) {
                    return new MapScheduleChange($candidate, $this->findDirectionOfTheNextChange($isOpen));
                }
            }
        }

        return null;
    }

    /**
     * @return list<string> times of day (H:i)
     */
    private function collectCandidateTimesOfDay(TimeRuleContainer $timeRuleContainer): array
    {
        $candidateTimesOfDay = [self::START_OF_DAY];

        foreach ($timeRuleContainer->getTimeRules() as $timeRule) {
            foreach ($timeRule->getStateChangeTimesOfDay() as $stateChangeTimeOfDay) {
                $candidateTimesOfDay[] = $stateChangeTimeOfDay;
            }
        }

        return array_values(array_unique($candidateTimesOfDay));
    }

    /**
     * The state may also change when the clocks jump, without any time of day of the rules being reached.
     *
     * @param list<string> $candidateTimesOfDay
     * @return list<DateTimeImmutable>
     */
    private function buildSortedCandidates(DayScheduleCalculationContext $context, string $calendarDate, array $candidateTimesOfDay): array
    {
        $candidatesByTimestamp = [];

        foreach ($candidateTimesOfDay as $candidateTimeOfDay) {
            foreach (WallClockTimeResolver::findInstants($calendarDate, $candidateTimeOfDay, $context->utcOffsets, $context->timeZone) as $candidate) {
                $candidatesByTimestamp[$candidate->getTimestamp()] = $candidate;
            }
        }

        foreach ($context->clockChanges as $clockChange) {
            if ($clockChange->format('Y-m-d') === $calendarDate) {
                $candidatesByTimestamp[$clockChange->getTimestamp()] = $clockChange;
            }
        }

        ksort($candidatesByTimestamp);

        return array_values($candidatesByTimestamp);
    }
}
