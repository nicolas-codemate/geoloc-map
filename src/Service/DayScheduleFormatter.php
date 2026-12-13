<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\Weekday;
use App\Model\DaySchedule;
use App\Model\WallClockInterval;
use LogicException;

final readonly class DayScheduleFormatter
{
    /**
     * @param list<DaySchedule> $daySchedules
     *
     * @return list<array{heading: string, fullName: string, particularDayLabel: ?string, periodsDescription: string, periods: list<array{label: string, startPercent: string, lengthPercent: string}>}>
     */
    public function buildGridDays(array $daySchedules): array
    {
        return array_map(function (DaySchedule $daySchedule): array {
            $weekday = $this->getWeekday($daySchedule);
            $wallClockIntervals = $daySchedule->wallClockIntervals;

            return [
                'heading' => sprintf('%s %s', $weekday->getFrenchAbbreviation(), $daySchedule->startOfDay->format('d/m')),
                'fullName' => sprintf('%s %s', mb_strtolower($weekday->getFrenchLabel()), $daySchedule->startOfDay->format('d/m')),
                'particularDayLabel' => $this->describeParticularDayInGrid($daySchedule),
                'periodsDescription' => $this->describePeriods($wallClockIntervals),
                'periods' => array_map($this->buildGridPeriod(...), $wallClockIntervals),
            ];
        }, $daySchedules);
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
            $this->describePeriods($daySchedule->wallClockIntervals),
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
        return $daySchedule->particularDayName ?? throw new LogicException('Only a particular day has a name.');
    }

    private function getDecidingRuleNumber(DaySchedule $daySchedule): int
    {
        if (null === $daySchedule->decidingRulePosition) {
            throw new LogicException('A particular day is always decided by the rule that cites it.');
        }

        return $daySchedule->decidingRulePosition + 1;
    }

    /**
     * @param list<WallClockInterval> $wallClockIntervals
     */
    private function describePeriods(array $wallClockIntervals): string
    {
        if ([] === $wallClockIntervals) {
            return 'fermé';
        }

        if (1 === count($wallClockIntervals) && $wallClockIntervals[0]->isWholeDay()) {
            return 'ouvert toute la journée';
        }

        return FrenchListJoiner::joinWithCommasAndAnd(array_map($this->describeWallClockInterval(...), $wallClockIntervals));
    }

    private function describeWallClockInterval(WallClockInterval $wallClockInterval): string
    {
        return sprintf('%s à %s', $this->formatMinuteOfDay($wallClockInterval->startMinute), $this->formatMinuteOfDay($wallClockInterval->endMinute - 1));
    }

    private function formatMinuteOfDay(int $minuteOfDay): string
    {
        return FrenchHourFormatter::formatPivotTime(sprintf('%02d:%02d', intdiv($minuteOfDay, 60), $minuteOfDay % 60));
    }

    /**
     * @return array{label: string, startPercent: string, lengthPercent: string}
     */
    private function buildGridPeriod(WallClockInterval $wallClockInterval): array
    {
        return [
            'label' => $this->describeWallClockInterval($wallClockInterval),
            'startPercent' => $this->formatPercent($wallClockInterval->startMinute),
            'lengthPercent' => $this->formatPercent($wallClockInterval->endMinute - $wallClockInterval->startMinute),
        ];
    }

    private function formatPercent(int $minutes): string
    {
        return sprintf('%.4F', $minutes / WallClockInterval::MINUTES_PER_DAY * 100);
    }
}
