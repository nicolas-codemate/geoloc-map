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
                fn (OpeningPeriod $openingPeriod): array => $this->buildGridPeriod($daySchedule, $openingPeriod),
                $daySchedule->openingPeriods,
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
        $openingPeriods = $daySchedule->openingPeriods;

        if ([] === $openingPeriods) {
            return 'fermé';
        }

        if (1 === count($openingPeriods) && $this->isWholeDay($daySchedule, $openingPeriods[0])) {
            return 'ouvert toute la journée';
        }

        return $this->joinWithCommasAndAnd(array_map(
            fn (OpeningPeriod $openingPeriod): string => $this->describePeriod($openingPeriod),
            $openingPeriods,
        ));
    }

    private function isWholeDay(DaySchedule $daySchedule, OpeningPeriod $openingPeriod): bool
    {
        return $openingPeriod->opensAt->getTimestamp() === $daySchedule->startOfDay->getTimestamp()
            && $this->closesAfterTheDay($daySchedule, $openingPeriod);
    }

    private function closesAfterTheDay(DaySchedule $daySchedule, OpeningPeriod $openingPeriod): bool
    {
        return $openingPeriod->closesAt->format('Y-m-d') !== $daySchedule->startOfDay->format('Y-m-d');
    }

    private function describePeriod(OpeningPeriod $openingPeriod): string
    {
        return sprintf(
            '%s à %s',
            FrenchHourFormatter::formatInstant($openingPeriod->opensAt),
            FrenchHourFormatter::formatInstant($this->findLastOpenMinute($openingPeriod)),
        );
    }

    /**
     * @return array{label: string, startPercent: string, lengthPercent: string}
     */
    private function buildGridPeriod(DaySchedule $daySchedule, OpeningPeriod $openingPeriod): array
    {
        $startMinute = $this->getMinuteOfDay($openingPeriod->opensAt);
        $endMinute = $this->closesAfterTheDay($daySchedule, $openingPeriod)
            ? self::MINUTES_PER_DAY
            : $this->getMinuteOfDay($this->findLastOpenMinute($openingPeriod)) + 1;

        return [
            'label' => $this->describePeriod($openingPeriod),
            'startPercent' => $this->formatPercent($startMinute),
            'lengthPercent' => $this->formatPercent($endMinute - $startMinute),
        ];
    }

    private function findLastOpenMinute(OpeningPeriod $openingPeriod): DateTimeImmutable
    {
        return $openingPeriod->closesAt->modify(sprintf('-%d seconds', self::SECONDS_PER_MINUTE));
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
