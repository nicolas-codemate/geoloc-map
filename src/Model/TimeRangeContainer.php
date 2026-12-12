<?php

declare(strict_types=1);


namespace App\Model;

use App\Service\FrenchHolidayCalculator;
use Stringable;
use Symfony\Component\Clock\DatePoint;

class TimeRangeContainer implements Stringable
{
    /**
     * @var TimeRange[]
     */
    private array $ranges;

    public function __construct(
        private readonly FrenchHolidayCalculator $calculator,
        TimeRange ...$ranges,
    ) {
        $this->ranges = $ranges;
    }

    public function matches(DatePoint $date): bool
    {
        if (empty($this->ranges)) {
            return true;
        }

        return $this->findDecidingTimeRange($date)?->isOpen($date) ?? false;
    }

    public function findDecidingTimeRange(DatePoint $date): ?TimeRange
    {
        foreach ($this->ranges as $range) {
            if ($range->appliesTo($date, $this->calculator)) {
                return $range;
            }
        }

        return null;
    }

    /**
     * @return list<TimeRange>
     */
    public function getTimeRanges(): array
    {
        return array_values($this->ranges);
    }

    public function __toString(): string
    {
        return implode(', ', array_map(static fn(TimeRange $range) => (string)$range, $this->ranges));
    }
}

