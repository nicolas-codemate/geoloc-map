<?php

declare(strict_types=1);

namespace App\Model;

final readonly class WallClockInterval
{
    public const int MINUTES_PER_DAY = 1440;

    /**
     * @param int $startMinute first open minute of the day
     * @param int $endMinute   minute after the last open one, 1440 for the end of the day
     */
    public function __construct(
        public int $startMinute,
        public int $endMinute,
    ) {
    }

    public static function wholeDay(): self
    {
        return new self(0, self::MINUTES_PER_DAY);
    }

    public function isWholeDay(): bool
    {
        return 0 === $this->startMinute && self::MINUTES_PER_DAY === $this->endMinute;
    }

    public function contains(int $minuteOfDay): bool
    {
        return $this->startMinute <= $minuteOfDay && $minuteOfDay < $this->endMinute;
    }
}
