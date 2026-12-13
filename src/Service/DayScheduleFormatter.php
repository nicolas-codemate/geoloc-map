<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\FrenchDateFormat;
use App\Enum\Weekday;
use App\Model\DayMatcherType;
use App\Model\DaySchedule;
use App\Model\OpeningPeriod;
use DateTimeImmutable;
use LogicException;

final readonly class DayScheduleFormatter
{
    private const int MINUTES_PER_DAY = 1440;

    private const int SECONDS_PER_MINUTE = 60;

    public function __construct(
        private FrenchHolidayCalculator $frenchHolidayCalculator,
    ) {
    }

    /**
     * @param list<DaySchedule> $daySchedules
     *
     * @return list<array{heading: string, fullName: string, particularDayLabel: ?string, periodsDescription: string, periods: list<array{label: string, startPercent: string, lengthPercent: string}>}>
     */
    public function buildGridDays(array $daySchedules): array
    {
        return array_map(fn (DaySchedule $daySchedule): array => [
            'heading' => sprintf('%s %s', $this->getWeekday($daySchedule)->getFrenchAbbreviation(), $daySchedule->startOfDay->format('d/m')),
            'fullName' => sprintf('%s %s', mb_strtolower($this->getWeekday($daySchedule)->getFrenchLabel()), $daySchedule->startOfDay->format('d/m')),
            'particularDayLabel' => $this->describeParticularDayInGrid($daySchedule),
            'periodsDescription' => $this->describePeriods($daySchedule),
            'periods' => array_map(
                fn (array $wallClockInterval): array => $this->buildGridPeriod(...$wallClockInterval),
                $this->buildWallClockIntervals($daySchedule),
            ),
        ], $daySchedules);
    }

    /**
     * @param list<DaySchedule> $daySchedules
     *
     * @return list<string>
     */
    public function buildParticularDayLines(array $daySchedules): array
    {
        return array_map(fn (DaySchedule $daySchedule): string => sprintf(
            "%s %s, %s\u{202F}: %s (règle %d)",
            $this->getWeekday($daySchedule)->getFrenchAbbreviation(),
            $daySchedule->startOfDay->format('d/m'),
            $this->describeParticularDayName($daySchedule),
            $this->describePeriods($daySchedule),
            $this->getDecidingRuleNumber($daySchedule),
        ), $daySchedules);
    }

    private function getWeekday(DaySchedule $daySchedule): Weekday
    {
        return Weekday::from($daySchedule->startOfDay->format('l'));
    }

    private function describeParticularDayInGrid(DaySchedule $daySchedule): ?string
    {
        if (!$daySchedule->isParticularDay()) {
            return null;
        }

        return sprintf('%s, règle %d', $this->describeParticularDayName($daySchedule), $this->getDecidingRuleNumber($daySchedule));
    }

    private function describeParticularDayName(DaySchedule $daySchedule): string
    {
        $particularDayMatcher = $daySchedule->particularDayMatcher;
        if (null === $particularDayMatcher) {
            throw new LogicException('Only a particular day has a name.');
        }

        return match ($particularDayMatcher->getType()) {
            DayMatcherType::Holiday,
            DayMatcherType::AllFrenchHolidays => $this->describeHoliday($daySchedule),
            DayMatcherType::FixedMonthDay => FrenchDateFormat::DayAndMonth->formatPivotDate((string) $particularDayMatcher),
            DayMatcherType::FullDate => FrenchDateFormat::DayMonthAndYear->formatPivotDate((string) $particularDayMatcher),
            DayMatcherType::DayOfWeek => throw new LogicException('A weekday does not make a particular day.'),
        };
    }

    private function describeHoliday(DaySchedule $daySchedule): string
    {
        $holiday = $this->frenchHolidayCalculator->isHoliday($daySchedule->startOfDay);
        if (null === $holiday) {
            throw new LogicException('A holiday matcher matched a day that is not a holiday.');
        }

        return $holiday->getFrenchName();
    }

    private function getDecidingRuleNumber(DaySchedule $daySchedule): int
    {
        if (null === $daySchedule->decidingRulePosition) {
            throw new LogicException('A particular day is always decided by the rule that cites it.');
        }

        return $daySchedule->decidingRulePosition + 1;
    }

    private function describePeriods(DaySchedule $daySchedule): string
    {
        $wallClockIntervals = $this->buildWallClockIntervals($daySchedule);

        if ([] === $wallClockIntervals) {
            return 'fermé';
        }

        if ([[0, self::MINUTES_PER_DAY]] === $wallClockIntervals) {
            return 'ouvert toute la journée';
        }

        return $this->joinWithCommasAndAnd(array_map(
            fn (array $wallClockInterval): string => $this->describeWallClockInterval(...$wallClockInterval),
            $wallClockIntervals,
        ));
    }

    private function describeWallClockInterval(int $startMinute, int $endMinute): string
    {
        return sprintf('%s à %s', $this->formatMinuteOfDay($startMinute), $this->formatMinuteOfDay($endMinute - 1));
    }

    private function formatMinuteOfDay(int $minuteOfDay): string
    {
        return FrenchHourFormatter::formatPivotTime(sprintf('%02d:%02d', intdiv($minuteOfDay, 60), $minuteOfDay % 60));
    }

    /**
     * The day is shown on its wall clock: when the clocks are turned back, the hour lived twice is drawn once, so the
     * periods are cut where the clocks go back and the minutes they cover are merged.
     *
     * @return list<array{int, int}> sorted [first open minute of the day, minute after the last open one]
     */
    private function buildWallClockIntervals(DaySchedule $daySchedule): array
    {
        $wallClockIntervals = [];
        foreach ($daySchedule->openingPeriods as $openingPeriod) {
            foreach ($this->cutWhereTheClocksGoBack($openingPeriod) as $wallClockMonotonicPeriod) {
                $wallClockIntervals[] = [
                    $this->getMinuteOfDay($wallClockMonotonicPeriod->opensAt),
                    $this->closesAfterTheDay($daySchedule, $wallClockMonotonicPeriod)
                        ? self::MINUTES_PER_DAY
                        : $this->getMinuteOfDay($this->findLastOpenMinute($wallClockMonotonicPeriod)) + 1,
                ];
            }
        }

        sort($wallClockIntervals);

        $mergedWallClockIntervals = [];
        foreach ($wallClockIntervals as [$startMinute, $endMinute]) {
            $lastIndex = array_key_last($mergedWallClockIntervals);
            if (null !== $lastIndex && $startMinute <= $mergedWallClockIntervals[$lastIndex][1]) {
                $mergedWallClockIntervals[$lastIndex][1] = max($mergedWallClockIntervals[$lastIndex][1], $endMinute);
                continue;
            }

            $mergedWallClockIntervals[] = [$startMinute, $endMinute];
        }

        return $mergedWallClockIntervals;
    }

    /**
     * @return list<OpeningPeriod>
     */
    private function cutWhereTheClocksGoBack(OpeningPeriod $openingPeriod): array
    {
        $timeZone = $openingPeriod->opensAt->getTimezone();
        $timeZoneTransitions = $timeZone->getTransitions($openingPeriod->opensAt->getTimestamp(), $openingPeriod->closesAt->getTimestamp() - 1) ?: [];

        $wallClockMonotonicPeriods = [];
        $opensAt = $openingPeriod->opensAt;
        $utcOffsetBeforeTheChange = $opensAt->getOffset();
        foreach (array_slice($timeZoneTransitions, 1) as $timeZoneTransition) {
            $clocksGoBack = $timeZoneTransition['offset'] < $utcOffsetBeforeTheChange;
            $utcOffsetBeforeTheChange = $timeZoneTransition['offset'];
            if (!$clocksGoBack) {
                continue;
            }

            $clockChange = new DateTimeImmutable('@' . $timeZoneTransition['ts'])->setTimezone($timeZone);
            $wallClockMonotonicPeriods[] = new OpeningPeriod($opensAt, $clockChange);
            $opensAt = $clockChange;
        }
        $wallClockMonotonicPeriods[] = new OpeningPeriod($opensAt, $openingPeriod->closesAt);

        return $wallClockMonotonicPeriods;
    }

    private function closesAfterTheDay(DaySchedule $daySchedule, OpeningPeriod $openingPeriod): bool
    {
        return $openingPeriod->closesAt->format('Y-m-d') !== $daySchedule->startOfDay->format('Y-m-d');
    }

    /**
     * @return array{label: string, startPercent: string, lengthPercent: string}
     */
    private function buildGridPeriod(int $startMinute, int $endMinute): array
    {
        return [
            'label' => $this->describeWallClockInterval($startMinute, $endMinute),
            'startPercent' => $this->formatPercent($startMinute),
            'lengthPercent' => $this->formatPercent($endMinute - $startMinute),
        ];
    }

    /**
     * Subtracts on the timestamp: a calendar subtraction across a clock change does not remove one real minute.
     */
    private function findLastOpenMinute(OpeningPeriod $openingPeriod): DateTimeImmutable
    {
        return $openingPeriod->closesAt->setTimestamp($openingPeriod->closesAt->getTimestamp() - self::SECONDS_PER_MINUTE);
    }

    private function getMinuteOfDay(DateTimeImmutable $instant): int
    {
        return (int) $instant->format('G') * 60 + (int) $instant->format('i');
    }

    private function formatPercent(int $minutes): string
    {
        return sprintf('%.4F', $minutes / self::MINUTES_PER_DAY * 100);
    }

    /**
     * @param list<string> $parts
     */
    private function joinWithCommasAndAnd(array $parts): string
    {
        if (count($parts) <= 1) {
            return implode('', $parts);
        }

        $lastPart = array_pop($parts);

        return sprintf('%s et %s', implode(', ', $parts), $lastPart);
    }
}
