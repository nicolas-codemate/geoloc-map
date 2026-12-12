<?php

declare(strict_types=1);

namespace App\Form\Model;

use App\Entity\TimeRuleDefinition;
use App\Enum\FrenchHoliday;
use App\Enum\TimeRuleMode;
use App\Enum\Weekday;
use App\Exception\InvalidDayMatcherException;
use App\Model\DayMatcher;
use App\Model\DayMatcherType;
use App\Validator\TimeRuleDaysRequirements;
use App\Validator\TimeSlotsRequirements;
use LogicException;
use Symfony\Component\Validator\Constraints as Assert;

final class TimeRuleSettings
{
    private const string ALL_FRENCH_HOLIDAYS_KEYWORD = 'french_holidays';

    /** @var list<Weekday> */
    public array $weekdays = [];

    public bool $allFrenchHolidays = false;

    /** @var list<FrenchHoliday> */
    public array $holidays = [];

    /** @var list<string> */
    public array $annualDates = [];

    /** @var list<string> */
    public array $fullDates = [];

    #[Assert\NotNull(message: 'Choisissez un mode.')]
    public ?TimeRuleMode $mode = TimeRuleMode::TimeSlots;

    /** @var list<TimeSlotSettings> */
    public array $timeSlots = [];

    public static function fromTimeRuleDefinition(TimeRuleDefinition $timeRuleDefinition): self
    {
        $timeRuleSettings = new self();
        $timeRuleSettings->mode = $timeRuleDefinition->getMode();

        $storedHolidays = [];

        foreach ($timeRuleDefinition->getDays() as $storedDay) {
            try {
                $dayMatcher = DayMatcher::fromString($storedDay);
            } catch (InvalidDayMatcherException) {
                continue;
            }

            $normalizedDay = (string) $dayMatcher;
            match ($dayMatcher->getType()) {
                DayMatcherType::DayOfWeek => $timeRuleSettings->weekdays[] = Weekday::from($normalizedDay),
                DayMatcherType::AllFrenchHolidays => $timeRuleSettings->allFrenchHolidays = true,
                DayMatcherType::Holiday => $storedHolidays[] = FrenchHoliday::from($normalizedDay),
                DayMatcherType::FixedMonthDay => $timeRuleSettings->annualDates[] = $normalizedDay,
                DayMatcherType::FullDate => $timeRuleSettings->fullDates[] = $normalizedDay,
            };
        }

        if ($timeRuleSettings->allFrenchHolidays || self::includesEveryHoliday($storedHolidays)) {
            $timeRuleSettings->allFrenchHolidays = true;
            $timeRuleSettings->holidays = FrenchHoliday::cases();
        } else {
            $timeRuleSettings->holidays = self::keepHolidaysInCalendarOrder($storedHolidays);
        }

        foreach ($timeRuleDefinition->getTimeSlots() as $storedTimeSlot) {
            $timeSlotSettings = new TimeSlotSettings();
            $timeSlotSettings->startTime = $storedTimeSlot['startTime'];
            $timeSlotSettings->endTime = $storedTimeSlot['endTime'];
            $timeRuleSettings->timeSlots[] = $timeSlotSettings;
        }

        return $timeRuleSettings;
    }

    /**
     * @return list<string>
     */
    #[TimeRuleDaysRequirements(showsDatesInFrench: true)]
    public function getPivotDays(): array
    {
        $pivotDays = [];

        foreach (Weekday::cases() as $weekday) {
            if (in_array($weekday, $this->weekdays, true)) {
                $pivotDays[] = $weekday->value;
            }
        }

        if ($this->allFrenchHolidays || self::includesEveryHoliday($this->holidays)) {
            $pivotDays[] = self::ALL_FRENCH_HOLIDAYS_KEYWORD;
        } else {
            foreach (self::keepHolidaysInCalendarOrder($this->holidays) as $holiday) {
                $pivotDays[] = $holiday->getKeyword();
            }
        }

        return [...$pivotDays, ...$this->annualDates, ...$this->fullDates];
    }

    /**
     * @param list<FrenchHoliday> $holidays
     */
    private static function includesEveryHoliday(array $holidays): bool
    {
        return count(self::keepHolidaysInCalendarOrder($holidays)) === count(FrenchHoliday::cases());
    }

    /**
     * @param list<FrenchHoliday> $holidays
     *
     * @return list<FrenchHoliday>
     */
    private static function keepHolidaysInCalendarOrder(array $holidays): array
    {
        return array_values(array_filter(
            FrenchHoliday::cases(),
            static fn (FrenchHoliday $holiday): bool => in_array($holiday, $holidays, true),
        ));
    }

    /**
     * @return list<array{startTime: string, endTime: string}>|null
     */
    #[TimeSlotsRequirements(showsTimesInFrench: true)]
    public function getPivotTimeSlots(): ?array
    {
        if (TimeRuleMode::TimeSlots !== $this->mode) {
            return null;
        }

        $pivotTimeSlots = [];
        foreach ($this->timeSlots as $timeSlot) {
            $pivotTimeSlots[] = ['startTime' => $timeSlot->startTime ?? '', 'endTime' => $timeSlot->endTime ?? ''];
        }

        return $pivotTimeSlots;
    }

    /**
     * @return array{days: list<string>, mode: TimeRuleMode, timeSlots: list<array{startTime: string, endTime: string}>}
     */
    public function toTimeRuleValues(): array
    {
        if (null === $this->mode) {
            throw new LogicException('A time rule without mode cannot be stored.');
        }

        return [
            'days' => $this->getPivotDays(),
            'mode' => $this->mode,
            'timeSlots' => $this->getPivotTimeSlots() ?? [],
        ];
    }
}
