<?php

declare(strict_types=1);


namespace App\Model;

use App\Enum\TimeRuleMode;
use App\Exception\InvalidTimeRangeException;
use App\Service\FrenchHolidayCalculator;
use Stringable;
use Symfony\Component\Clock\DatePoint;

class TimeRange implements Stringable
{
    public const string DEFAULT_START_TIME = '00:00';
    public const string DEFAULT_END_TIME = '23:59';
    public const string OPEN_KEYWORD = 'open';
    public const string CLOSED_KEYWORD = 'closed';

    private const int MINUTES_PER_DAY = 24 * 60;

    /**
     * @param DayMatcher[]   $dayMatchers
     * @param list<TimeSlot> $timeSlots   Empty for an open or closed all day rule
     */
    private function __construct(
        private readonly array $dayMatchers,
        private readonly TimeRuleMode $mode,
        private readonly array $timeSlots,
    ) {
    }

    /**
     * @param DayMatcher[] $dayMatchers
     * @param string       $startTime   "open", "closed" or the start of the only time slot
     */
    public static function fromStartTimeAndEndTime(
        array $dayMatchers,
        string $startTime = self::DEFAULT_START_TIME,
        string $endTime = self::DEFAULT_END_TIME,
    ): self {
        if (self::OPEN_KEYWORD === $startTime) {
            return new self($dayMatchers, TimeRuleMode::OpenAllDay, []);
        }

        if (self::CLOSED_KEYWORD === $startTime) {
            return new self($dayMatchers, TimeRuleMode::ClosedAllDay, []);
        }

        return new self($dayMatchers, TimeRuleMode::TimeSlots, [new TimeSlot($startTime, $endTime)]);
    }

    /**
     * @param DayMatcher[]   $dayMatchers
     * @param list<TimeSlot> $timeSlots
     */
    public static function fromTimeSlots(array $dayMatchers, array $timeSlots): self
    {
        if ([] === $timeSlots) {
            throw new InvalidTimeRangeException('A time rule needs at least one time slot');
        }

        $acceptedTimeSlots = [];

        foreach ($timeSlots as $timeSlot) {
            $timeSlot->assertDoesNotOverlap($acceptedTimeSlots);
            $acceptedTimeSlots[] = $timeSlot;
        }

        return new self($dayMatchers, TimeRuleMode::TimeSlots, $timeSlots);
    }

    /**
     * @return list<DayMatcher>
     */
    public function getDayMatchers(): array
    {
        return array_values($this->dayMatchers);
    }

    public function appliesTo(DatePoint $date, FrenchHolidayCalculator $calculator): bool
    {
        foreach ($this->dayMatchers as $dayMatcher) {
            if ($dayMatcher->matches($date, $calculator)) {
                return true;
            }
        }

        return false;
    }

    public function isOpen(DatePoint $date): bool
    {
        return match ($this->mode) {
            TimeRuleMode::ClosedAllDay => false,
            TimeRuleMode::OpenAllDay => true,
            TimeRuleMode::TimeSlots => $this->isInsideOneOfTheTimeSlots($date),
        };
    }

    /**
     * @return list<string> times of day (H:i) at which this range may switch between open and closed
     */
    public function getStateChangeTimesOfDay(): array
    {
        if (TimeRuleMode::TimeSlots !== $this->mode) {
            return [];
        }

        $stateChangeTimes = [];

        foreach ($this->listOpenWallClockIntervals() as $openWallClockInterval) {
            $stateChangeTimes[] = $this->convertToTimeOfDay($openWallClockInterval->startMinute);

            if ($openWallClockInterval->endMinute < WallClockInterval::MINUTES_PER_DAY) {
                $stateChangeTimes[] = $this->convertToTimeOfDay($openWallClockInterval->endMinute);
            }
        }

        return $stateChangeTimes;
    }

    /**
     * @return list<WallClockInterval> the minutes of a day this range keeps open, in the order of its slots
     */
    public function listOpenWallClockIntervals(): array
    {
        return match ($this->mode) {
            TimeRuleMode::ClosedAllDay => [],
            TimeRuleMode::OpenAllDay => [WallClockInterval::wholeDay()],
            TimeRuleMode::TimeSlots => array_map(
                fn (TimeSlot $timeSlot): WallClockInterval => new WallClockInterval(
                    $this->convertToMinuteOfDay($timeSlot->startTime),
                    $this->convertToMinuteOfDay($timeSlot->endTime) + 1,
                ),
                $this->timeSlots,
            ),
        };
    }

    public function __toString(): string
    {
        $days = array_map(fn(DayMatcher $dm) => (string) $dm, $this->dayMatchers);

        $schedule = match ($this->mode) {
            TimeRuleMode::OpenAllDay => self::OPEN_KEYWORD,
            TimeRuleMode::ClosedAllDay => self::CLOSED_KEYWORD,
            TimeRuleMode::TimeSlots => implode(', ', array_map(fn(TimeSlot $timeSlot) => (string) $timeSlot, $this->timeSlots)),
        };

        return sprintf('TimeRange: %s, %s', implode(', ', $days), $schedule);
    }

    /**
     * @return list<string> every minute of a day (H:i), in order
     */
    public static function listMinutesOfDay(): array
    {
        $minutesOfDay = [];

        for ($minuteIndex = 0; $minuteIndex < self::MINUTES_PER_DAY; ++$minuteIndex) {
            $minutesOfDay[] = sprintf('%02d:%02d', intdiv($minuteIndex, 60), $minuteIndex % 60);
        }

        return $minutesOfDay;
    }

    private function convertToMinuteOfDay(string $timeOfDay): int
    {
        [$hours, $minutes] = explode(':', $timeOfDay);

        return (int) $hours * 60 + (int) $minutes;
    }

    private function convertToTimeOfDay(int $minuteOfDay): string
    {
        return sprintf('%02d:%02d', intdiv($minuteOfDay, 60), $minuteOfDay % 60);
    }

    private function isInsideOneOfTheTimeSlots(DatePoint $date): bool
    {
        $currentTime = $date->format('H:i');

        foreach ($this->timeSlots as $timeSlot) {
            if ($timeSlot->contains($currentTime)) {
                return true;
            }
        }

        return false;
    }
}
