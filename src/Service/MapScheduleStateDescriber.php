<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ScheduleChangeDirection;
use App\Enum\ScheduleStateReason;
use App\Enum\Weekday;
use App\Model\MapScheduleChange;
use App\Model\MapScheduleState;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final readonly class MapScheduleStateDescriber
{
    private const int DAYS_FROM_WHICH_THE_DATE_IS_SHOWN = 7;

    private const int SECONDS_PER_MINUTE = 60;

    /**
     * @param list<string> $ruleSummariesByPosition summary of each rule, indexed by 0-based position
     */
    public function describe(MapScheduleState $mapScheduleState, array $ruleSummariesByPosition, DateTimeImmutable $now): string
    {
        return match ($mapScheduleState->reason) {
            ScheduleStateReason::ManualClosure => $this->describeManualClosure($mapScheduleState, $now),
            ScheduleStateReason::NoTimeRule,
            ScheduleStateReason::NoApplicableTimeRule,
            ScheduleStateReason::DecidingTimeRule => $this->describeCurrentState($mapScheduleState, $ruleSummariesByPosition)
                . ' '
                . $this->describeNextChange($mapScheduleState->nextChange, $now),
        };
    }

    public function describeManualClosureEnd(?DateTimeImmutable $reopensAt, DateTimeImmutable $now): string
    {
        if (null === $reopensAt) {
            return "jusqu'à réouverture";
        }

        if (0 === $this->countDaysFromToday($reopensAt, $now)) {
            return sprintf("jusqu'à %s aujourd'hui", FrenchHourFormatter::formatInstant($reopensAt));
        }

        return sprintf("jusqu'au %s", $this->describeDayAndTime($reopensAt, $now));
    }

    public function describeClosedMap(?MapScheduleChange $nextChange, DateTimeImmutable $now): string
    {
        if (null === $nextChange) {
            return 'Carte fermée';
        }

        return match ($nextChange->direction) {
            ScheduleChangeDirection::Opening => sprintf('Carte fermée, réouverture %s', $this->describeDayAndTime($nextChange->changeAt, $now)),
            ScheduleChangeDirection::Closing => throw new LogicException('A closed map can only open next.'),
        };
    }

    private function describeManualClosure(MapScheduleState $mapScheduleState, DateTimeImmutable $now): string
    {
        $manualClosure = $mapScheduleState->manualClosure
            ?? throw new LogicException('A manual closure state always carries its closure.');

        return sprintf('Actuellement fermée manuellement, %s.', $this->describeManualClosureEnd($manualClosure->reopensAt, $now));
    }

    /**
     * @param list<string> $ruleSummariesByPosition
     */
    private function describeCurrentState(MapScheduleState $mapScheduleState, array $ruleSummariesByPosition): string
    {
        $stateLabel = $mapScheduleState->isOpen ? 'Actuellement ouverte' : 'Actuellement fermée';

        $reasonLabel = match ($mapScheduleState->reason) {
            ScheduleStateReason::DecidingTimeRule => $this->describeDecidingRule($mapScheduleState, $ruleSummariesByPosition),
            ScheduleStateReason::NoApplicableTimeRule => "aucune règle ne s'applique à ce jour",
            ScheduleStateReason::NoTimeRule => "la carte n'a aucune règle",
            ScheduleStateReason::ManualClosure => throw new LogicException('A manual closure is described by describe().'),
        };

        return sprintf('%s, %s.', $stateLabel, $reasonLabel);
    }

    /**
     * @param list<string> $ruleSummariesByPosition
     */
    private function describeDecidingRule(MapScheduleState $mapScheduleState, array $ruleSummariesByPosition): string
    {
        $decidingRulePosition = $mapScheduleState->decidingRulePosition
            ?? throw new LogicException('A deciding time rule always has a position.');

        return sprintf('règle n° %d (%s)', $decidingRulePosition + 1, $ruleSummariesByPosition[$decidingRulePosition]);
    }

    private function describeNextChange(?MapScheduleChange $nextChange, DateTimeImmutable $now): string
    {
        if (null === $nextChange) {
            return 'Aucun changement prévu.';
        }

        return match ($nextChange->direction) {
            ScheduleChangeDirection::Opening => sprintf('Prochaine ouverture : %s.', $this->describeDayAndTime($nextChange->changeAt, $now)),
            ScheduleChangeDirection::Closing => $this->describeClosing($nextChange, $now),
        };
    }

    private function describeDayAndTime(DateTimeImmutable $instant, DateTimeImmutable $now): string
    {
        return sprintf('%s à %s', $this->describeDay($instant, $now), FrenchHourFormatter::formatInstant($instant));
    }

    private function describeClosing(MapScheduleChange $nextChange, DateTimeImmutable $now): string
    {
        $lastOpenMinute = $nextChange->changeAt->setTimestamp($nextChange->changeAt->getTimestamp() - self::SECONDS_PER_MINUTE);

        return sprintf(
            'Prochaine fermeture : %s après %s.',
            $this->describeDay($lastOpenMinute, $now),
            FrenchHourFormatter::formatInstant($lastOpenMinute),
        );
    }

    private function describeDay(DateTimeImmutable $instant, DateTimeImmutable $now): string
    {
        $daysFromToday = $this->countDaysFromToday($instant, $now);

        if (0 === $daysFromToday) {
            return "aujourd'hui";
        }

        $instantDay = $this->toMidnightUtcOfCalendarDay($instant, $now->getTimezone());
        $weekdayLabel = mb_strtolower(Weekday::from($instantDay->format('l'))->getFrenchLabel());

        if ($daysFromToday < self::DAYS_FROM_WHICH_THE_DATE_IS_SHOWN) {
            return $weekdayLabel;
        }

        return $weekdayLabel . ' ' . $instantDay->format('d/m/Y');
    }

    private function countDaysFromToday(DateTimeImmutable $instant, DateTimeImmutable $now): int
    {
        $timeZone = $now->getTimezone();
        $instantDay = $this->toMidnightUtcOfCalendarDay($instant, $timeZone);
        $todayDay = $this->toMidnightUtcOfCalendarDay($now, $timeZone);

        return (int) $todayDay->diff($instantDay)->format('%r%a');
    }

    private function toMidnightUtcOfCalendarDay(DateTimeImmutable $instant, DateTimeZone $timeZone): DateTimeImmutable
    {
        $calendarDate = $instant->setTimezone($timeZone)->format('Y-m-d');

        return new DateTimeImmutable($calendarDate . ' 00:00:00', new DateTimeZone('UTC'));
    }
}
