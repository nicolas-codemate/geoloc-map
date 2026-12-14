<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\DayMatcherType;
use App\Enum\FrenchHoliday;
use App\Enum\Weekday;
use App\Exception\InvalidDayMatcherException;
use App\Model\CoveredDays;
use App\Model\DayMatcher;
use DateTimeImmutable;

final readonly class ShadowedTimeRuleDetector
{
    public function __construct(private FrenchHolidayCalculator $frenchHolidayCalculator)
    {
    }

    /**
     * A rule is shadowed when every one of its days is surely covered by the rules before it.
     * The check is conservative: a doubtful case is never reported.
     *
     * @param list<list<string>> $pivotDaysOfEachRule
     *
     * @return list<int>
     */
    public function findShadowedRuleIndexes(array $pivotDaysOfEachRule): array
    {
        $shadowedRuleIndexes = [];
        $coverage = new CoveredDays();

        foreach ($pivotDaysOfEachRule as $ruleIndex => $pivotDays) {
            $dayMatchers = $this->parseDayMatchers($pivotDays);

            if ([] !== $dayMatchers && $this->areAllDaysCovered($dayMatchers, $coverage)) {
                $shadowedRuleIndexes[] = $ruleIndex;
            }

            foreach ($dayMatchers as $dayMatcher) {
                $coverage->add($dayMatcher);
            }
        }

        return $shadowedRuleIndexes;
    }

    /**
     * @param list<string> $pivotDays
     *
     * @return list<DayMatcher>
     */
    private function parseDayMatchers(array $pivotDays): array
    {
        $dayMatchers = [];

        foreach ($pivotDays as $pivotDay) {
            try {
                $dayMatchers[] = DayMatcher::fromString($pivotDay);
            } catch (InvalidDayMatcherException) {
                continue;
            }
        }

        return $dayMatchers;
    }

    /**
     * @param list<DayMatcher> $dayMatchers
     */
    private function areAllDaysCovered(array $dayMatchers, CoveredDays $coverage): bool
    {
        foreach ($dayMatchers as $dayMatcher) {
            if (!$this->isDayCovered($dayMatcher, $coverage)) {
                return false;
            }
        }

        return true;
    }

    private function isDayCovered(DayMatcher $dayMatcher, CoveredDays $coverage): bool
    {
        if ($coverage->coversEveryWeekday()) {
            return true;
        }

        return match ($dayMatcher->getType()) {
            DayMatcherType::DayOfWeek => $coverage->coversWeekday($dayMatcher->getWeekday()),
            DayMatcherType::AllFrenchHolidays => $this->areAllFrenchHolidaysCovered($coverage),
            DayMatcherType::Holiday => $this->isHolidayCovered($dayMatcher->getHoliday(), $coverage),
            DayMatcherType::FixedMonthDay => $this->isFixedMonthDayCovered($dayMatcher->getFixedMonthDay(), $coverage),
            DayMatcherType::FullDate => $this->isFullDateCovered($dayMatcher, $coverage),
        };
    }

    private function isHolidayCovered(FrenchHoliday $holiday, CoveredDays $coverage): bool
    {
        if ($coverage->coversAllFrenchHolidays() || $coverage->coversHoliday($holiday)) {
            return true;
        }

        $fixedWeekday = $holiday->getFixedWeekday();

        if (null !== $fixedWeekday && $coverage->coversWeekday($fixedWeekday)) {
            return true;
        }

        $fixedMonthDay = $holiday->getFixedMonthDay();

        return null !== $fixedMonthDay && $coverage->coversFixedMonthDay($fixedMonthDay);
    }

    private function areAllFrenchHolidaysCovered(CoveredDays $coverage): bool
    {
        return array_all(FrenchHoliday::cases(), fn (FrenchHoliday $holiday): bool => $this->isHolidayCovered($holiday, $coverage));
    }

    private function isFixedMonthDayCovered(string $fixedMonthDay, CoveredDays $coverage): bool
    {
        if ($coverage->coversFixedMonthDay($fixedMonthDay)) {
            return true;
        }

        foreach (FrenchHoliday::cases() as $holiday) {
            if ($holiday->getFixedMonthDay() !== $fixedMonthDay) {
                continue;
            }

            return $coverage->coversAllFrenchHolidays() || $coverage->coversHoliday($holiday);
        }

        return false;
    }

    private function isFullDateCovered(DayMatcher $dayMatcher, CoveredDays $coverage): bool
    {
        $fullDate = $dayMatcher->getFullDate();

        if ($coverage->coversFullDate($fullDate)) {
            return true;
        }

        if (!$dayMatcher->designatesAnExistingDate()) {
            return false;
        }

        $date = new DateTimeImmutable($fullDate);

        if ($coverage->coversWeekday(Weekday::from($date->format('l'))) || $coverage->coversFixedMonthDay($date->format('m-d'))) {
            return true;
        }

        $holiday = $this->frenchHolidayCalculator->isHoliday($date);

        return null !== $holiday && ($coverage->coversAllFrenchHolidays() || $coverage->coversHoliday($holiday));
    }
}
