<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MapDefinition;
use App\Enum\ScheduleChangeDirection;
use App\Enum\ScheduleStateReason;
use App\Model\MapScheduleChange;
use App\Model\MapScheduleState;
use App\Model\TimeRange;
use App\Model\TimeRangeContainer;
use DateTimeImmutable;
use Symfony\Component\Clock\DatePoint;

final readonly class MapScheduleStateCalculator
{
    private const string START_OF_DAY = '00:00';

    private const int LAST_DAY_OFFSET_TO_SCAN = 366;

    public function __construct(
        private MapConfigBuilder $mapConfigBuilder,
        private MapDefinitionConverter $mapDefinitionConverter,
        private FrenchHolidayCalculator $frenchHolidayCalculator,
    ) {
    }

    public function calculateForMapDefinition(MapDefinition $mapDefinition, DateTimeImmutable $now): MapScheduleState
    {
        $pivotMapConfiguration = $this->mapDefinitionConverter->toPivot($mapDefinition, []);

        return $this->calculate($pivotMapConfiguration['time_ranges'], $mapDefinition->getName(), $now);
    }

    /**
     * The next change is searched within one year after $now.
     *
     * @param mixed $pivotTimeRanges the "time_ranges" value of one map in pivot format
     */
    public function calculate(mixed $pivotTimeRanges, string $mapName, DateTimeImmutable $now): MapScheduleState
    {
        $timeRanges = $this->mapConfigBuilder->buildTimeRanges($pivotTimeRanges, $mapName);
        $timeRangeContainer = new TimeRangeContainer($this->frenchHolidayCalculator, ...array_values($timeRanges));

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
        $startOfToday = $now->setTime(0, 0);

        for ($dayOffset = 0; $dayOffset <= self::LAST_DAY_OFFSET_TO_SCAN; ++$dayOffset) {
            $day = $startOfToday->modify("+{$dayOffset} days");

            foreach ($this->buildSortedCandidates($day, $candidateTimesOfDay) as $candidate) {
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
     * @param list<string> $candidateTimesOfDay
     * @return list<DateTimeImmutable>
     */
    private function buildSortedCandidates(DateTimeImmutable $day, array $candidateTimesOfDay): array
    {
        $candidates = [];

        foreach ($candidateTimesOfDay as $candidateTimeOfDay) {
            [$hours, $minutes] = explode(':', $candidateTimeOfDay);
            $candidates[] = $day->setTime((int) $hours, (int) $minutes);
        }

        usort($candidates, static fn (DateTimeImmutable $first, DateTimeImmutable $second): int => $first->getTimestamp() <=> $second->getTimestamp());

        return $candidates;
    }
}
