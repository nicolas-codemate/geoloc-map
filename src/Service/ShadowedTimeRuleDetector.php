<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\FrenchHoliday;
use App\Exception\InvalidDayMatcherException;
use App\Model\CoveredDays;
use App\Model\DayMatcher;
use App\Model\DayMatcherType;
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

        $day = (string) $dayMatcher;

        return match ($dayMatcher->getType()) {
            DayMatcherType::DayOfWeek => $coverage->coversWeekday($day),
            DayMatcherType::AllFrenchHolidays => $this->areAllFrenchHolidaysCovered($coverage),
            DayMatcherType::Holiday => $this->isHolidayCovered(FrenchHoliday::from($day), $coverage),
            DayMatcherType::FixedMonthDay => $this->isMonthDayCovered($day, $coverage),
            DayMatcherType::FullDate => $this->isFullDateCovered($dayMatcher, $coverage),
        };
    }

    private function isHolidayCovered(FrenchHoliday $holiday, CoveredDays $coverage): bool
    {
        if ($coverage->coversAllFrenchHolidays() || $coverage->coversHoliday($holiday)) {
            return true;
        }

        $fixedWeekday = $holiday->getFixedWeekday();

        if (null !== $fixedWeekday && $coverage->coversWeekday($fixedWeekday->value)) {
            return true;
        }

        $fixedMonthDay = $holiday->getFixedMonthDay();

        return null !== $fixedMonthDay && $coverage->coversMonthDay($fixedMonthDay);
    }

    private function areAllFrenchHolidaysCovered(CoveredDays $coverage): bool
    {
        return $coverage->coversAllFrenchHolidays()
            || array_all(FrenchHoliday::cases(), fn (FrenchHoliday $holiday): bool => $this->isHolidayCovered($holiday, $coverage));
    }

    private function isMonthDayCovered(string $monthDay, CoveredDays $coverage): bool
    {
        if ($coverage->coversMonthDay($monthDay)) {
            return true;
        }

        foreach (FrenchHoliday::cases() as $holiday) {
            if ($holiday->getFixedMonthDay() !== $monthDay) {
                continue;
            }

            return $coverage->coversAllFrenchHolidays() || $coverage->coversHoliday($holiday);
        }

        return false;
    }

    private function isFullDateCovered(DayMatcher $dayMatcher, CoveredDays $coverage): bool
    {
        $fullDate = (string) $dayMatcher;

        if ($coverage->coversFullDate($fullDate)) {
            return true;
        }

        if (!$dayMatcher->designatesAnExistingDate()) {
            return false;
        }

        $date = new DateTimeImmutable($fullDate);

        if ($coverage->coversWeekday($date->format('l')) || $coverage->coversMonthDay($date->format('m-d'))) {
            return true;
        }

        $holiday = $this->frenchHolidayCalculator->isHoliday($date);

        return null !== $holiday && ($coverage->coversAllFrenchHolidays() || $coverage->coversHoliday($holiday));
    }
}
