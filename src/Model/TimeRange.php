<?php

declare(strict_types=1);


namespace App\Model;

use App\Exception\InvalidTimeRangeException;
use App\Service\FrenchHolidayCalculator;
use Stringable;
use Symfony\Component\Clock\DatePoint;

class TimeRange implements Stringable
{
    /** @var list<TimeSlot> */
    private readonly array $timeSlots;

    private readonly ?string $legacyKeyword;

    /**
     * @param DayMatcher[]       $dayMatchers
     * @param list<TimeSlot>|null $timeSlots When given, startTime and endTime are ignored
     */
    public function __construct(
        private readonly array $dayMatchers,
        string $startTime = '00:00',
        string $endTime = '23:59',
        ?array $timeSlots = null,
    ) {
        if (null === $timeSlots) {
            $this->timeSlots = [new TimeSlot($startTime, $endTime)];
            $this->legacyKeyword = in_array($startTime, ['open', 'closed'], true) ? $startTime : null;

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
        if ($this->legacyKeyword === 'closed') {
            return false;
        }

        if ($this->legacyKeyword === 'open') {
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
     * @param list<TimeSlot> $timeSlots
     */
    private function assertValidTimeSlots(array $timeSlots): void
    {
        if ([] === $timeSlots) {
            throw new InvalidTimeRangeException('A time range needs at least one time slot');
        }

        foreach ($timeSlots as $position => $timeSlot) {
            $timeSlot->assertValid();

            foreach (array_slice($timeSlots, 0, $position) as $earlierTimeSlot) {
                if ($earlierTimeSlot->overlaps($timeSlot)) {
                    throw new InvalidTimeRangeException(sprintf(
                        'Time slots "%s" and "%s" overlap',
                        $earlierTimeSlot,
                        $timeSlot,
                    ));
                }
            }
        }
    }
}
