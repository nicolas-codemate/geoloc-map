<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Enum\MapOpeningState;
use App\Enum\ScheduleChangeDirection;
use App\Enum\ScheduleStateReason;
use App\Model\MapScheduleChange;
use App\Model\MapScheduleState;
use App\Model\TimeRange;
use App\Model\TimeRangeContainer;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\DatePoint;

final readonly class MapScheduleStateCalculator
{
    private const string START_OF_DAY = '00:00';

    private const int LAST_DAY_OFFSET_TO_SCAN = 366;

    private const int SECONDS_PER_DAY = 86400;

    public function __construct(
        private MapConfigBuilder $mapConfigBuilder,
        private MapDefinitionConverter $mapDefinitionConverter,
        private FrenchHolidayCalculator $frenchHolidayCalculator,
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

        $pivotMapConfiguration = $this->mapDefinitionConverter->toPivot($mapDefinition, []);
        $timeRanges = $this->mapConfigBuilder->buildTimeRanges($pivotMapConfiguration['time_ranges'], $mapDefinition->getName());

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
        $nextChange = $this->findNextChange($timeRanges, $timeRangeContainer, $isOpen, $now);

        if (null === $decidingTimeRange) {
            return new MapScheduleState($isOpen, ScheduleStateReason::NoApplicableTimeRule, null, $nextChange);
        }

        $decidingRulePosition = array_search($decidingTimeRange, $timeRanges, true);

        return new MapScheduleState($isOpen, ScheduleStateReason::DecidingTimeRule, (int) $decidingRulePosition, $nextChange);
    }

    /**
     * The next change is searched within one year after $now.
     */
    public function calculateNextChange(TimeRangeContainer $timeRangeContainer, DateTimeImmutable $now): ?MapScheduleChange
    {
        $now = $this->moveToNamedTimeZone($now);

        return $this->findNextChange($timeRangeContainer->getTimeRanges(), $timeRangeContainer, $this->isOpen($timeRangeContainer, $now), $now);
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
        $timeZoneTransitions = $timeZone->getTransitions($now->getTimestamp(), $searchEnd->getTimestamp() + self::SECONDS_PER_DAY) ?: [];
        $utcOffsets = array_values(array_unique([$now->getOffset(), ...array_column($timeZoneTransitions, 'offset')]));
        $clockChanges = array_map(
            fn (array $timeZoneTransition): DateTimeImmutable => $this->instantAtTimestamp($timeZoneTransition['ts'], $timeZone),
            array_slice($timeZoneTransitions, 1),
        );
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
                    return new MapScheduleChange(
                        $candidate,
                        $isOpen ? ScheduleChangeDirection::Closing : ScheduleChangeDirection::Opening,
                    );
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
     * A time of day has no instant on the day the clocks skip it and two on the day they repeat it; the state may
     * also change when the clocks jump, without any time of day of the rules being reached.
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
        $midnightOfCalendarDateInUtc = new DateTimeImmutable($calendarDate, new DateTimeZone('UTC'))->getTimestamp();

        foreach ($candidateTimesOfDay as $candidateTimeOfDay) {
            [$hours, $minutes] = explode(':', $candidateTimeOfDay);
            $wallClockTimestamp = $midnightOfCalendarDateInUtc + (int) $hours * 3600 + (int) $minutes * 60;

            foreach ($utcOffsets as $utcOffset) {
                $candidate = $this->instantAtTimestamp($wallClockTimestamp - $utcOffset, $timeZone);

                if ($candidate->format('Y-m-d H:i') === $calendarDate . ' ' . $candidateTimeOfDay) {
                    $candidatesByTimestamp[$candidate->getTimestamp()] = $candidate;
                }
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

    private function instantAtTimestamp(int $timestamp, DateTimeZone $timeZone): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $timestamp)->setTimezone($timeZone);
    }
}
