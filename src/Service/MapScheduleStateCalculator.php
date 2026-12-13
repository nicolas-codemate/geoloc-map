<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Enum\MapOpeningState;
use App\Enum\ScheduleChangeDirection;
use App\Enum\ScheduleStateReason;
use App\Model\DayMatcher;
use App\Model\DaySchedule;
use App\Model\MapScheduleChange;
use App\Model\MapScheduleState;
use App\Model\OpeningPeriod;
use App\Model\TimeRange;
use App\Model\TimeRangeContainer;
use App\Model\WallClockInterval;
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

    public function calculateForMapDefinition(MapDefinition $mapDefinition, DateTimeImmutable $now): MapScheduleState
    {
        $manualClosure = $mapDefinition->getManualClosure();
        if (null !== $manualClosure && $manualClosure->isActiveAt($now)) {
            return new MapScheduleState(false, ScheduleStateReason::ManualClosure, null, null, $manualClosure);
        }

        $pivotMapConfiguration = $this->mapDefinitionConverter->toPivot($mapDefinition, []);

        return $this->calculate($pivotMapConfiguration['time_ranges'], $mapDefinition->getName(), $now);
    }

    public function determineOpeningStateForMapDefinition(MapDefinition $mapDefinition, DateTimeImmutable $now): MapOpeningState
    {
        $manualClosure = $mapDefinition->getManualClosure();
        if (null !== $manualClosure && $manualClosure->isActiveAt($now)) {
            return MapOpeningState::ClosedManually;
        }

        $timeRanges = $this->buildTimeRangesOfMapDefinition($mapDefinition);

        return $this->isOpen($this->buildTimeRangeContainer($timeRanges), $now)
            ? MapOpeningState::OpenByTimeRules
            : MapOpeningState::ClosedByTimeRules;
    }

    public function isOpen(TimeRangeContainer $timeRangeContainer, DateTimeImmutable $now): bool
    {
        return $timeRangeContainer->matches(DatePoint::createFromInterface($this->moveToNamedTimeZone($now)));
    }

    /**
     * The next change is searched within one year after $now.
     *
     * @param mixed $pivotTimeRanges the "time_ranges" value of one map in pivot format
     */
    public function calculate(mixed $pivotTimeRanges, string $mapName, DateTimeImmutable $now): MapScheduleState
    {
        $now = $this->moveToNamedTimeZone($now);
        $timeRanges = $this->mapConfigBuilder->buildTimeRanges($pivotTimeRanges, $mapName);
        $timeRangeContainer = $this->buildTimeRangeContainer($timeRanges);

        $nowPoint = DatePoint::createFromInterface($now);
        $isOpen = $timeRangeContainer->matches($nowPoint);

        if ([] === $timeRanges) {
            return new MapScheduleState($isOpen, ScheduleStateReason::NoTimeRule, null, null);
        }

        $decidingTimeRange = $timeRangeContainer->findDecidingTimeRange($nowPoint);
        $nextChange = $this->findRememberedNextChange($mapName, array_values($timeRanges), $timeRangeContainer, $isOpen, $now);

        if (null === $decidingTimeRange) {
            return new MapScheduleState($isOpen, ScheduleStateReason::NoApplicableTimeRule, null, $nextChange);
        }

        $decidingRulePosition = array_search($decidingTimeRange, $timeRanges, true);

        return new MapScheduleState($isOpen, ScheduleStateReason::DecidingTimeRule, (int) $decidingRulePosition, $nextChange);
    }

    /**
     * The next change is searched within one year after $now.
     */
    public function calculateNextChange(string $mapName, TimeRangeContainer $timeRangeContainer, DateTimeImmutable $now): ?MapScheduleChange
    {
        $now = $this->moveToNamedTimeZone($now);

        return $this->findRememberedNextChange($mapName, $timeRangeContainer->getTimeRanges(), $timeRangeContainer, $this->isOpen($timeRangeContainer, $now), $now);
    }

    /**
     * The search walks up to a year of days, so its result is shared by every call until it may change. Each map has
     * its own entry: two maps with the same rules may be asked at different instants, a closed map at its reopening.
     *
     * @param list<TimeRange> $timeRanges
     */
    private function findRememberedNextChange(
        string $mapName,
        array $timeRanges,
        TimeRangeContainer $timeRangeContainer,
        bool $isOpen,
        DateTimeImmutable $now,
    ): ?MapScheduleChange {
        $timeRulesFingerprint = hash('xxh128', serialize([$mapName, $now->getTimezone()->getName(), $timeRanges]));
        $nextChangeItem = $this->geolocatedObjectsCache->getItem(self::NEXT_SCHEDULE_CHANGE_CACHE_KEY_PREFIX . $timeRulesFingerprint);
        $earlierSearch = $nextChangeItem->isHit() ? $nextChangeItem->get() : null;
        if ($this->isEarlierSearchValidAt($earlierSearch, $isOpen, $now)) {
            return $this->rebuildRememberedNextChange($earlierSearch, $now->getTimezone());
        }

        $nextChange = $this->findNextChange($timeRanges, $timeRangeContainer, $isOpen, $now);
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
     * @param array<int, TimeRange> $timeRanges
     */
    private function buildTimeRangeContainer(array $timeRanges): TimeRangeContainer
    {
        return new TimeRangeContainer($this->frenchHolidayCalculator, ...array_values($timeRanges));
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
     * The opening periods of the $numberOfDays calendar days starting with the day of $now, from the time rules only:
     * an active manual closure is ignored.
     *
     * @return list<DaySchedule>
     */
    public function calculateDaySchedules(MapDefinition $mapDefinition, DateTimeImmutable $now, int $numberOfDays): array
    {
        $context = $this->prepareDayScheduleCalculation($mapDefinition, $now, "+{$numberOfDays} days");

        $daySchedules = [];
        for ($dayOffset = 0; $dayOffset < $numberOfDays; ++$dayOffset) {
            $startOfDay = $this->findStartOfDay($context, $context->firstCalendarDay->modify("+{$dayOffset} days"));
            $dayPoint = DatePoint::createFromInterface($startOfDay);
            $daySchedules[] = $this->calculateDaySchedule(
                $context,
                $startOfDay,
                $this->findParticularDayMatcher($context->timeRanges, $dayPoint)?->nameParticularDay($dayPoint, $this->frenchHolidayCalculator),
            );
        }

        return $daySchedules;
    }

    /**
     * The days of the year starting with the day of $now that a rule cites by a date or a holiday, from the time rules
     * only: an active manual closure is ignored.
     *
     * @return list<DaySchedule>
     */
    public function calculateParticularDaySchedules(MapDefinition $mapDefinition, DateTimeImmutable $now, int $maximumCount): array
    {
        $context = $this->prepareDayScheduleCalculation($mapDefinition, $now, '+1 year');
        if (!$this->citesAParticularDay($context->timeRanges)) {
            return [];
        }

        $dayAfterLastCalendarDay = $context->firstCalendarDay->modify('+1 year');

        $particularDaySchedules = [];
        for ($calendarDay = $context->firstCalendarDay; $calendarDay < $dayAfterLastCalendarDay; $calendarDay = $calendarDay->modify('+1 day')) {
            if (count($particularDaySchedules) >= $maximumCount) {
                break;
            }

            $startOfDay = $this->findStartOfDay($context, $calendarDay);
            $dayPoint = DatePoint::createFromInterface($startOfDay);
            $particularDayName = $this->findParticularDayMatcher($context->timeRanges, $dayPoint)?->nameParticularDay($dayPoint, $this->frenchHolidayCalculator);
            if (null === $particularDayName) {
                continue;
            }

            $particularDaySchedules[] = $this->calculateDaySchedule($context, $startOfDay, $particularDayName);
        }

        return $particularDaySchedules;
    }

    private function prepareDayScheduleCalculation(MapDefinition $mapDefinition, DateTimeImmutable $now, string $calculatedPeriodLength): DayScheduleCalculationContext
    {
        $now = $this->moveToNamedTimeZone($now);
        $timeRanges = $this->buildTimeRangesOfMapDefinition($mapDefinition);
        $timeZone = $now->getTimezone();
        [$utcOffsets, $clockChanges] = WallClockTimeResolver::collectUtcOffsetsAndClockChanges($timeZone, $now->getTimestamp(), $now->modify($calculatedPeriodLength)->getTimestamp());

        return new DayScheduleCalculationContext(
            $timeRanges,
            $this->buildTimeRangeContainer($timeRanges),
            $this->collectCandidateTimesOfDay($timeRanges),
            $utcOffsets,
            $clockChanges,
            $timeZone,
            new DateTimeImmutable($now->format('Y-m-d'), new DateTimeZone('UTC')),
        );
    }

    /**
     * @param array<int, TimeRange> $timeRanges
     */
    private function citesAParticularDay(array $timeRanges): bool
    {
        foreach ($timeRanges as $timeRange) {
            foreach ($timeRange->getDayMatchers() as $dayMatcher) {
                if (null !== $dayMatcher->getType()->getParticularDayNamingRank()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, TimeRange>
     */
    private function buildTimeRangesOfMapDefinition(MapDefinition $mapDefinition): array
    {
        $pivotMapConfiguration = $this->mapDefinitionConverter->toPivot($mapDefinition, []);

        return $this->mapConfigBuilder->buildTimeRanges($pivotMapConfiguration['time_ranges'], $mapDefinition->getName());
    }

    /**
     * @param DateTimeImmutable $calendarDay midnight UTC of the calendar date
     */
    private function findStartOfDay(DayScheduleCalculationContext $context, DateTimeImmutable $calendarDay): DateTimeImmutable
    {
        return $this->buildSortedCandidates($calendarDay->format('Y-m-d'), [self::START_OF_DAY], $context->utcOffsets, $context->clockChanges, $context->timeZone)[0];
    }

    private function calculateDaySchedule(DayScheduleCalculationContext $context, DateTimeImmutable $startOfDay, ?string $particularDayName): DaySchedule
    {
        $calendarDay = new DateTimeImmutable($startOfDay->format('Y-m-d'), new DateTimeZone('UTC'));
        $candidates = $this->buildSortedCandidates($calendarDay->format('Y-m-d'), $context->candidateTimesOfDay, $context->utcOffsets, $context->clockChanges, $context->timeZone);
        $startOfNextDay = $this->findStartOfDay($context, $calendarDay->modify('+1 day'));

        $openingPeriods = [];
        $opensAt = null;
        foreach ($candidates as $candidate) {
            $isOpenAtCandidate = $context->timeRangeContainer->matches(DatePoint::createFromInterface($candidate));

            if ($isOpenAtCandidate && null === $opensAt) {
                $opensAt = $candidate;
            } elseif (!$isOpenAtCandidate && null !== $opensAt) {
                $openingPeriods[] = new OpeningPeriod($opensAt, $candidate);
                $opensAt = null;
            }
        }

        if (null !== $opensAt) {
            $openingPeriods[] = new OpeningPeriod($opensAt, $startOfNextDay);
        }

        $decidingTimeRange = $context->timeRangeContainer->findDecidingTimeRange(DatePoint::createFromInterface($startOfDay));
        $decidingRulePosition = null === $decidingTimeRange ? null : (int) array_search($decidingTimeRange, $context->timeRanges, true);

        return new DaySchedule(
            $startOfDay,
            $openingPeriods,
            $this->calculateWallClockIntervals($context, $calendarDay->format('Y-m-d'), $decidingTimeRange),
            $decidingRulePosition,
            $particularDayName,
        );
    }

    /**
     * @return list<WallClockInterval>
     */
    private function calculateWallClockIntervals(DayScheduleCalculationContext $context, string $calendarDate, ?TimeRange $decidingTimeRange): array
    {
        if ([] !== $context->timeRanges && null === $decidingTimeRange) {
            return [];
        }

        $wallClockIntervals = null === $decidingTimeRange ? [WallClockInterval::wholeDay()] : $decidingTimeRange->listOpenWallClockIntervals();
        foreach ($context->clockChanges as $clockChange) {
            $skippedMinutes = $this->findSkippedMinutesOnCalendarDate($clockChange, $calendarDate);
            if (null === $skippedMinutes) {
                continue;
            }

            [$firstSkippedMinute, $firstMinuteAfterTheJump] = $skippedMinutes;
            $wallClockIntervals = $this->applySkippedMinutes($wallClockIntervals, $firstSkippedMinute, $firstMinuteAfterTheJump);
        }

        return $this->mergeWallClockIntervals($wallClockIntervals);
    }

    /**
     * The skipped minutes belong to the day of the wall clock time just before the jump: in America/Nuuk the clocks
     * go from Saturday 28/03/2026 23:00 to Sunday 00:00, so the Saturday loses 23:00-23:59 and the Sunday nothing.
     *
     * @return array{int, int}|null the first skipped minute of $calendarDate and the minute after the last one, 1440 when they run to the end of the day
     */
    private function findSkippedMinutesOnCalendarDate(DateTimeImmutable $clockChange, string $calendarDate): ?array
    {
        $clockChangeTimestamp = $clockChange->getTimestamp();
        $utcOffsetBeforeTheChange = $clockChange->getTimezone()->getOffset(new DateTimeImmutable('@' . ($clockChangeTimestamp - 1)));
        $utcOffsetAfterTheChange = $clockChange->getOffset();
        if ($utcOffsetAfterTheChange <= $utcOffsetBeforeTheChange) {
            return null;
        }

        $wallClockTimeBeforeTheJump = new DateTimeImmutable('@' . ($clockChangeTimestamp + $utcOffsetBeforeTheChange));
        $wallClockTimeAfterTheJump = new DateTimeImmutable('@' . ($clockChangeTimestamp + $utcOffsetAfterTheChange));
        $jumpStartsOnCalendarDate = $wallClockTimeBeforeTheJump->format('Y-m-d') === $calendarDate;
        $jumpEndsOnCalendarDate = $wallClockTimeAfterTheJump->format('Y-m-d') === $calendarDate;

        if ($jumpStartsOnCalendarDate) {
            $firstMinuteAfterTheJump = $jumpEndsOnCalendarDate ? $this->findMinuteOfDay($wallClockTimeAfterTheJump) : WallClockInterval::MINUTES_PER_DAY;

            return [$this->findMinuteOfDay($wallClockTimeBeforeTheJump), $firstMinuteAfterTheJump];
        }

        $firstMinuteAfterTheJump = $this->findMinuteOfDay($wallClockTimeAfterTheJump);
        if (!$jumpEndsOnCalendarDate || 0 === $firstMinuteAfterTheJump) {
            return null;
        }

        return [0, $firstMinuteAfterTheJump];
    }

    private function findMinuteOfDay(DateTimeImmutable $wallClockTime): int
    {
        return (int) $wallClockTime->format('G') * 60 + (int) $wallClockTime->format('i');
    }

    /**
     * The skipped minutes are never lived, so they are removed. A day open on both sides of the jump stays one
     * continuous period, so then they are shown open: 01:00-02:10 and 02:40-18:00 on 29/03/2026 read 1h à 18h. A jump
     * that ends the day leaves no minute after it: a day open just before stays open to its end.
     *
     * @param list<WallClockInterval> $wallClockIntervals
     *
     * @return list<WallClockInterval>
     */
    private function applySkippedMinutes(array $wallClockIntervals, int $firstSkippedMinute, int $firstMinuteAfterTheJump): array
    {
        $isOpenBeforeTheJump = $this->isMinuteOpen($wallClockIntervals, $firstSkippedMinute - 1);
        $isOpenAfterTheJump = WallClockInterval::MINUTES_PER_DAY === $firstMinuteAfterTheJump || $this->isMinuteOpen($wallClockIntervals, $firstMinuteAfterTheJump);
        if ($isOpenBeforeTheJump && $isOpenAfterTheJump) {
            return [...$wallClockIntervals, new WallClockInterval($firstSkippedMinute, $firstMinuteAfterTheJump)];
        }

        $remainingIntervals = [];
        foreach ($wallClockIntervals as $wallClockInterval) {
            if ($wallClockInterval->startMinute < $firstSkippedMinute) {
                $remainingIntervals[] = new WallClockInterval($wallClockInterval->startMinute, min($wallClockInterval->endMinute, $firstSkippedMinute));
            }

            if ($wallClockInterval->endMinute > $firstMinuteAfterTheJump) {
                $remainingIntervals[] = new WallClockInterval(max($wallClockInterval->startMinute, $firstMinuteAfterTheJump), $wallClockInterval->endMinute);
            }
        }

        return $remainingIntervals;
    }

    /**
     * @param list<WallClockInterval> $wallClockIntervals
     */
    private function isMinuteOpen(array $wallClockIntervals, int $minuteOfDay): bool
    {
        foreach ($wallClockIntervals as $wallClockInterval) {
            if ($wallClockInterval->contains($minuteOfDay)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<WallClockInterval> $wallClockIntervals
     *
     * @return list<WallClockInterval> sorted, the overlapping or touching ones merged
     */
    private function mergeWallClockIntervals(array $wallClockIntervals): array
    {
        usort($wallClockIntervals, static fn (WallClockInterval $first, WallClockInterval $second): int => $first->startMinute <=> $second->startMinute);

        $mergedIntervals = [];
        foreach ($wallClockIntervals as $wallClockInterval) {
            $lastIndex = array_key_last($mergedIntervals);
            if (null !== $lastIndex && $wallClockInterval->startMinute <= $mergedIntervals[$lastIndex]->endMinute) {
                $mergedIntervals[$lastIndex] = new WallClockInterval(
                    $mergedIntervals[$lastIndex]->startMinute,
                    max($mergedIntervals[$lastIndex]->endMinute, $wallClockInterval->endMinute),
                );
                continue;
            }

            $mergedIntervals[] = $wallClockInterval;
        }

        return $mergedIntervals;
    }

    /**
     * @param array<int, TimeRange> $timeRanges
     */
    private function findParticularDayMatcher(array $timeRanges, DatePoint $startOfDay): ?DayMatcher
    {
        $particularDayMatcher = null;
        $lowestNamingRank = null;

        foreach ($timeRanges as $timeRange) {
            foreach ($timeRange->getDayMatchers() as $dayMatcher) {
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

    /**
     * @param array<int|string, TimeRange> $timeRanges
     */
    private function findNextChange(
        array $timeRanges,
        TimeRangeContainer $timeRangeContainer,
        bool $isOpen,
        DateTimeImmutable $now,
    ): ?MapScheduleChange {
        $candidateTimesOfDay = $this->collectCandidateTimesOfDay($timeRanges);
        $searchEnd = $now->modify('+1 year');
        $timeZone = $now->getTimezone();
        [$utcOffsets, $clockChanges] = WallClockTimeResolver::collectUtcOffsetsAndClockChanges($timeZone, $now->getTimestamp(), $searchEnd->getTimestamp());
        $firstCalendarDay = new DateTimeImmutable($now->format('Y-m-d'), new DateTimeZone('UTC'));

        for ($dayOffset = 0; $dayOffset <= self::LAST_DAY_OFFSET_TO_SCAN; ++$dayOffset) {
            $calendarDate = $firstCalendarDay->modify("+{$dayOffset} days")->format('Y-m-d');
            $candidates = $this->buildSortedCandidates($calendarDate, $candidateTimesOfDay, $utcOffsets, $clockChanges, $timeZone);

            foreach ($candidates as $candidate) {
                if ($candidate <= $now) {
                    continue;
                }

                if ($candidate > $searchEnd) {
                    return null;
                }

                if ($timeRangeContainer->matches(DatePoint::createFromInterface($candidate)) !== $isOpen) {
                    return new MapScheduleChange($candidate, $this->findDirectionOfTheNextChange($isOpen));
                }
            }
        }

        return null;
    }

    /**
     * @param array<int|string, TimeRange> $timeRanges
     * @return list<string> times of day (H:i)
     */
    private function collectCandidateTimesOfDay(array $timeRanges): array
    {
        $candidateTimesOfDay = [self::START_OF_DAY];

        foreach ($timeRanges as $timeRange) {
            foreach ($timeRange->getStateChangeTimesOfDay() as $stateChangeTimeOfDay) {
                $candidateTimesOfDay[] = $stateChangeTimeOfDay;
            }
        }

        return array_values(array_unique($candidateTimesOfDay));
    }

    /**
     * The state may also change when the clocks jump, without any time of day of the rules being reached.
     *
     * @param list<string>            $candidateTimesOfDay
     * @param list<int>               $utcOffsets          every UTC offset of the zone during the search
     * @param list<DateTimeImmutable> $clockChanges
     * @return list<DateTimeImmutable>
     */
    private function buildSortedCandidates(
        string $calendarDate,
        array $candidateTimesOfDay,
        array $utcOffsets,
        array $clockChanges,
        DateTimeZone $timeZone,
    ): array {
        $candidatesByTimestamp = [];

        foreach ($candidateTimesOfDay as $candidateTimeOfDay) {
            foreach (WallClockTimeResolver::findInstants($calendarDate, $candidateTimeOfDay, $utcOffsets, $timeZone) as $candidate) {
                $candidatesByTimestamp[$candidate->getTimestamp()] = $candidate;
            }
        }

        foreach ($clockChanges as $clockChange) {
            if ($clockChange->format('Y-m-d') === $calendarDate) {
                $candidatesByTimestamp[$clockChange->getTimestamp()] = $clockChange;
            }
        }

        ksort($candidatesByTimestamp);

        return array_values($candidatesByTimestamp);
    }
}
