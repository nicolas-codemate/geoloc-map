<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\FrenchHoliday;
use App\Enum\TimeRuleMode;
use App\Enum\Weekday;
use App\Exception\InvalidDayMatcherException;
use App\Model\DayMatcher;
use App\Model\DayMatcherType;

final readonly class TimeRuleSummaryFormatter
{
    private const int MINIMUM_CONSECUTIVE_WEEKDAYS_FOR_A_RANGE = 3;

    /**
     * @param list<string> $pivotDays
     * @param list<array{startTime: string, endTime: string}> $timeSlots
     */
    public function summarize(array $pivotDays, TimeRuleMode $mode, array $timeSlots): string
    {
        $summary = sprintf('%s : %s', $this->describeDays($pivotDays), $this->describeMode($mode, $timeSlots));

        return mb_strtoupper(mb_substr($summary, 0, 1)) . mb_substr($summary, 1);
    }

    /**
     * @param list<string> $pivotDays
     */
    private function describeDays(array $pivotDays): string
    {
        $weekdays = [];
        $includesAllFrenchHolidays = false;
        $holidays = [];
        $annualDates = [];
        $fullDates = [];
        $unrecognizedDays = [];

        foreach ($pivotDays as $pivotDay) {
            try {
                $dayMatcher = DayMatcher::fromString($pivotDay);
            } catch (InvalidDayMatcherException) {
                $unrecognizedDays[] = $pivotDay;

                continue;
            }

            $normalizedDay = (string) $dayMatcher;
            match ($dayMatcher->getType()) {
                DayMatcherType::DayOfWeek => $weekdays[$normalizedDay] = Weekday::from($normalizedDay),
                DayMatcherType::AllFrenchHolidays => $includesAllFrenchHolidays = true,
                DayMatcherType::Holiday => $holidays[$normalizedDay] = FrenchHoliday::from($normalizedDay),
                DayMatcherType::FixedMonthDay => $annualDates[$normalizedDay] = $this->formatAnnualDate($normalizedDay),
                DayMatcherType::FullDate => $fullDates[$normalizedDay] = $this->formatFullDate($normalizedDay),
            };
        }

        $parts = $this->describeWeekdays(array_values($weekdays));

        if ($includesAllFrenchHolidays) {
            $parts[] = 'jours fériés';
        }

        foreach (FrenchHoliday::cases() as $holiday) {
            if (isset($holidays[$holiday->value])) {
                $parts[] = $holiday->getFrenchName();
            }
        }

        return $this->joinWithCommasAndAnd([...$parts, ...array_values($annualDates), ...array_values($fullDates), ...$unrecognizedDays]);
    }

    /**
     * @param list<Weekday> $selectedWeekdays
     *
     * @return list<string>
     */
    private function describeWeekdays(array $selectedWeekdays): array
    {
        if ([] === $selectedWeekdays) {
            return [];
        }

        if (count($selectedWeekdays) === count(Weekday::cases())) {
            return ['tous les jours'];
        }

        $orderedWeekdays = array_values(array_filter(
            Weekday::cases(),
            static fn (Weekday $weekday): bool => in_array($weekday, $selectedWeekdays, true),
        ));

        $descriptions = [];
        foreach ($this->groupConsecutiveWeekdays($orderedWeekdays) as $consecutiveWeekdays) {
            $firstWeekday = $consecutiveWeekdays[0];
            $lastWeekday = $consecutiveWeekdays[count($consecutiveWeekdays) - 1];

            if (count($consecutiveWeekdays) >= self::MINIMUM_CONSECUTIVE_WEEKDAYS_FOR_A_RANGE) {
                $descriptions[] = sprintf('du %s au %s', mb_strtolower($firstWeekday->getFrenchLabel()), mb_strtolower($lastWeekday->getFrenchLabel()));

                continue;
            }

            foreach ($consecutiveWeekdays as $weekday) {
                $descriptions[] = mb_strtolower($weekday->getFrenchLabel());
            }
        }

        return $descriptions;
    }

    /**
     * @param list<Weekday> $orderedWeekdays
     *
     * @return list<list<Weekday>>
     */
    private function groupConsecutiveWeekdays(array $orderedWeekdays): array
    {
        $positionByWeekday = array_flip(array_map(static fn (Weekday $weekday): string => $weekday->value, Weekday::cases()));

        $groups = [];
        $currentGroup = [];
        $previousPosition = null;

        foreach ($orderedWeekdays as $weekday) {
            $position = $positionByWeekday[$weekday->value];

            if (null !== $previousPosition && $position !== $previousPosition + 1) {
                $groups[] = $currentGroup;
                $currentGroup = [];
            }

            $currentGroup[] = $weekday;
            $previousPosition = $position;
        }

        $groups[] = $currentGroup;

        return $groups;
    }

    private function formatAnnualDate(string $monthDay): string
    {
        [$month, $day] = explode('-', $monthDay);

        return sprintf('%s/%s', $day, $month);
    }

    private function formatFullDate(string $fullDate): string
    {
        [$year, $month, $day] = explode('-', $fullDate);

        return sprintf('%s/%s/%s', $day, $month, $year);
    }

    /**
     * @param list<array{startTime: string, endTime: string}> $timeSlots
     */
    private function describeMode(TimeRuleMode $mode, array $timeSlots): string
    {
        return match ($mode) {
            TimeRuleMode::TimeSlots => $this->joinWithCommasAndAnd(array_map(
                static fn (array $timeSlot): string => sprintf('%s à %s', $timeSlot['startTime'], $timeSlot['endTime']),
                $timeSlots,
            )),
            TimeRuleMode::OpenAllDay => 'ouvert toute la journée',
            TimeRuleMode::ClosedAllDay => 'fermé',
        };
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
