<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\WallClockInterval;
use DateTimeImmutable;
use DateTimeZone;

final class WallClockTimeResolver
{
    private const int SECONDS_PER_DAY = 86400;

    /**
     * The search covers whole calendar days: on the day the clocks change, the hours before the change have the
     * UTC offset that preceded it.
     *
     * @return array{list<int>, list<DateTimeImmutable>} every UTC offset of the zone from a day before $firstTimestamp to a day after $lastTimestamp, and its clock changes
     */
    public static function collectUtcOffsetsAndClockChanges(DateTimeZone $timeZone, int $firstTimestamp, int $lastTimestamp): array
    {
        $timeZoneTransitions = $timeZone->getTransitions($firstTimestamp - self::SECONDS_PER_DAY, $lastTimestamp + self::SECONDS_PER_DAY) ?: [];
        // A zone given by an abbreviation, like CET or GMT, has no transition at all.
        $utcOffsetAtFirstTimestamp = $timeZone->getOffset(new DateTimeImmutable('@' . $firstTimestamp));
        $utcOffsets = array_values(array_unique([$utcOffsetAtFirstTimestamp, ...array_column($timeZoneTransitions, 'offset')]));
        $clockChanges = array_map(
            fn (array $timeZoneTransition): DateTimeImmutable => new DateTimeImmutable('@' . $timeZoneTransition['ts'])->setTimezone($timeZone),
            array_slice($timeZoneTransitions, 1),
        );

        return [$utcOffsets, $clockChanges];
    }

    /**
     * @return list<DateTimeImmutable> sorted from the earliest
     */
    public static function findInstantsInZone(string $calendarDate, string $timeOfDay, DateTimeZone $timeZone): array
    {
        $wallClockTimestamp = self::calculateWallClockTimestamp($calendarDate, $timeOfDay);
        [$utcOffsets] = self::collectUtcOffsetsAndClockChanges($timeZone, $wallClockTimestamp, $wallClockTimestamp);

        return self::findInstants($calendarDate, $timeOfDay, $utcOffsets, $timeZone);
    }

    /**
     * A time of day has no instant on the day the clocks skip it and two on the day they repeat it, 2h30 on
     * 25/10/2026 is 02:30+02:00 then 02:30+01:00.
     *
     * @param list<int> $utcOffsets every UTC offset of the zone around the day
     *
     * @return list<DateTimeImmutable> sorted from the earliest
     */
    public static function findInstants(string $calendarDate, string $timeOfDay, array $utcOffsets, DateTimeZone $timeZone): array
    {
        $wallClockTimestamp = self::calculateWallClockTimestamp($calendarDate, $timeOfDay);

        $instantsByTimestamp = [];
        foreach ($utcOffsets as $utcOffset) {
            $candidate = new DateTimeImmutable('@' . ($wallClockTimestamp - $utcOffset))->setTimezone($timeZone);

            if ($candidate->format('Y-m-d H:i') === $calendarDate . ' ' . $timeOfDay) {
                $instantsByTimestamp[$candidate->getTimestamp()] = $candidate;
            }
        }

        ksort($instantsByTimestamp);

        return array_values($instantsByTimestamp);
    }

    /**
     * The skipped minutes belong to the day of the wall clock time just before the jump: in America/Nuuk the clocks
     * go from Saturday 28/03/2026 23:00 to Sunday 00:00, so the Saturday loses 23:00-23:59 and the Sunday nothing.
     *
     * @return WallClockInterval|null the skipped minutes of $calendarDate, ending at 1440 when they run to the end of the day
     */
    public static function findSkippedMinutesOnCalendarDate(DateTimeImmutable $clockChange, string $calendarDate): ?WallClockInterval
    {
        $clockChangeTimestamp = $clockChange->getTimestamp();
        $utcOffsetBeforeTheChange = $clockChange->getTimezone()->getOffset(new DateTimeImmutable('@' . ($clockChangeTimestamp - 1)));
        $utcOffsetAfterTheChange = $clockChange->getOffset();
        if ($utcOffsetAfterTheChange <= $utcOffsetBeforeTheChange) {
            return null;
        }

        $wallClockTimeBeforeTheJump = new DateTimeImmutable('@' . ($clockChangeTimestamp + $utcOffsetBeforeTheChange));
        $wallClockTimeAfterTheJump = new DateTimeImmutable('@' . ($clockChangeTimestamp + $utcOffsetAfterTheChange));
        $jumpStartsOnCalendarDate = $wallClockTimeBeforeTheJump->format('Y-m-d') === $calendarDate;
        $jumpEndsOnCalendarDate = $wallClockTimeAfterTheJump->format('Y-m-d') === $calendarDate;

        if ($jumpStartsOnCalendarDate) {
            $firstMinuteAfterTheJump = $jumpEndsOnCalendarDate ? self::findMinuteOfDay($wallClockTimeAfterTheJump) : WallClockInterval::MINUTES_PER_DAY;

            return new WallClockInterval(self::findMinuteOfDay($wallClockTimeBeforeTheJump), $firstMinuteAfterTheJump);
        }

        $firstMinuteAfterTheJump = self::findMinuteOfDay($wallClockTimeAfterTheJump);
        if (!$jumpEndsOnCalendarDate || 0 === $firstMinuteAfterTheJump) {
            return null;
        }

        return new WallClockInterval(0, $firstMinuteAfterTheJump);
    }

    /**
     * @return int the timestamp at which a UTC clock shows $timeOfDay on $calendarDate
     */
    private static function calculateWallClockTimestamp(string $calendarDate, string $timeOfDay): int
    {
        [$hours, $minutes] = explode(':', $timeOfDay);
        $midnightOfCalendarDateInUtc = new DateTimeImmutable($calendarDate, new DateTimeZone('UTC'))->getTimestamp();

        return $midnightOfCalendarDateInUtc + (int) $hours * 3600 + (int) $minutes * 60;
    }

    private static function findMinuteOfDay(DateTimeImmutable $wallClockTime): int
    {
        return (int) $wallClockTime->format('G') * 60 + (int) $wallClockTime->format('i');
    }
}
