<?php

declare(strict_types=1);


namespace App\Model;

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

    /** @var list<TimeSlot> */
    private readonly array $timeSlots;

    private readonly ?string $legacyKeyword;

    /**
     * @param DayMatcher[]       $dayMatchers
     * @param list<TimeSlot>|null $timeSlots When given, startTime and endTime are ignored
     */
    public function __construct(
        private readonly array $dayMatchers,
        string $startTime = self::DEFAULT_START_TIME,
        string $endTime = self::DEFAULT_END_TIME,
        ?array $timeSlots = null,
    ) {
        if (null === $timeSlots) {
            $this->timeSlots = [new TimeSlot($startTime, $endTime)];
            $this->legacyKeyword = in_array($startTime, [self::OPEN_KEYWORD, self::CLOSED_KEYWORD], true) ? $startTime : null;

            return;
        }

        $this->assertValidTimeSlots($timeSlots);
        $this->timeSlots = $timeSlots;
        $this->legacyKeyword = null;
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
        if ($this->legacyKeyword === self::CLOSED_KEYWORD) {
            return false;
        }

        if ($this->legacyKeyword === self::OPEN_KEYWORD) {
            return true;
        }

        $currentTime = $date->format('H:i');
        foreach ($this->timeSlots as $timeSlot) {
            if ($timeSlot->contains($currentTime)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scanning TimeSlot::contains() minute by minute keeps the result true to isOpen(), imported bounds such as
     * "24:00" or "18h00" included.
     *
     * @return list<string> times of day (H:i) at which this range may switch between open and closed
     */
    public function getStateChangeTimesOfDay(): array
    {
        if (null !== $this->legacyKeyword) {
            return [];
        }

        $stateChangeTimes = [];

        foreach ($this->timeSlots as $timeSlot) {
            $previousMinuteWasInsideSlot = false;

            foreach (self::listMinutesOfDay() as $minuteOfDay) {
                $minuteIsInsideSlot = $timeSlot->contains($minuteOfDay);

                if ($minuteIsInsideSlot !== $previousMinuteWasInsideSlot) {
                    $stateChangeTimes[] = $minuteOfDay;
                }

                $previousMinuteWasInsideSlot = $minuteIsInsideSlot;
            }
        }

        return $stateChangeTimes;
    }

    public function __toString(): string
    {
        $days = array_map(fn(DayMatcher $dm) => (string) $dm, $this->dayMatchers);

        $timeSlots = array_map(fn(TimeSlot $timeSlot) => (string) $timeSlot, $this->timeSlots);

        return sprintf(
            'TimeRange: %s, %s',
            implode(', ', $days),
            implode(', ', $timeSlots)
        );
    }

    /**
     * @return list<string> every minute of a day (H:i), in order
     */
    private static function listMinutesOfDay(): array
    {
        $minutesOfDay = [];

        for ($minuteIndex = 0; $minuteIndex < self::MINUTES_PER_DAY; ++$minuteIndex) {
            $minutesOfDay[] = sprintf('%02d:%02d', intdiv($minuteIndex, 60), $minuteIndex % 60);
        }

        return $minutesOfDay;
    }

    /**
     * @param list<TimeSlot> $timeSlots
     */
    private function assertValidTimeSlots(array $timeSlots): void
    {
        if ([] === $timeSlots) {
            throw new InvalidTimeRangeException('A time range needs at least one time slot');
        }

        $acceptedTimeSlots = [];

        foreach ($timeSlots as $timeSlot) {
            $timeSlot->assertValidAlongside($acceptedTimeSlots);
            $acceptedTimeSlots[] = $timeSlot;
        }
    }
}
