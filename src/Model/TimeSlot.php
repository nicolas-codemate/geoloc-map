<?php

declare(strict_types=1);

namespace App\Model;

use App\Exception\InvalidTimeRangeException;
use Stringable;

final readonly class TimeSlot implements Stringable
{
    private const string TIME_FORMAT_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';

    public function __construct(
        public string $startTime,
        public string $endTime,
    ) {
    }

    public static function isValidTime(string $time): bool
    {
        return 1 === preg_match(self::TIME_FORMAT_PATTERN, $time);
    }

    public function assertValid(): void
    {
        foreach ([$this->startTime, $this->endTime] as $time) {
            if (!self::isValidTime($time)) {
                throw new InvalidTimeRangeException(sprintf('Invalid time "%s" in time slot, expected HH:MM', $time));
            }
        }

        if ($this->startTime >= $this->endTime) {
            throw new InvalidTimeRangeException(sprintf(
                'Time slot start "%s" must be strictly before its end "%s"',
                $this->startTime,
                $this->endTime,
            ));
        }
    }

    /**
     * @param list<TimeSlot> $acceptedTimeSlots
     */
    public function assertValidAlongside(array $acceptedTimeSlots): void
    {
        $this->assertValid();

        foreach ($acceptedTimeSlots as $acceptedTimeSlot) {
            if ($acceptedTimeSlot->overlaps($this)) {
                throw new InvalidTimeRangeException(sprintf(
                    'Time slots "%s" and "%s" overlap',
                    $acceptedTimeSlot,
                    $this,
                ));
            }
        }
    }

    public function contains(string $currentTime): bool
    {
        return $currentTime >= $this->startTime && $currentTime <= $this->endTime;
    }

    public function overlaps(TimeSlot $otherTimeSlot): bool
    {
        return $this->startTime <= $otherTimeSlot->endTime && $otherTimeSlot->startTime <= $this->endTime;
    }

    public function __toString(): string
    {
        return sprintf('%s - %s', $this->startTime, $this->endTime);
    }
}
