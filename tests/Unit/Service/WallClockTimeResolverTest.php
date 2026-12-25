<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\WallClockTimeResolver;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WallClockTimeResolverTest extends TestCase
{
    public function testATimeSkippedWhenTheClocksGoForwardHasNoInstant(): void
    {
        $this->assertSame([], $this->findFormattedInstants('2026-03-29', '02:30'));
    }

    public function testATimeRepeatedWhenTheClocksGoBackHasTwoInstantsSortedFromTheEarliest(): void
    {
        $this->assertSame(
            ['2026-10-25T02:30:00+02:00', '2026-10-25T02:30:00+01:00'],
            $this->findFormattedInstants('2026-10-25', '02:30'),
        );
    }

    public function testAnOrdinaryTimeHasOneInstant(): void
    {
        $this->assertSame(['2026-06-15T08:00:00+02:00'], $this->findFormattedInstants('2026-06-15', '08:00'));
    }

    public function testClockChangesAreListedWithoutTheStateAtTheStartOfTheSearch(): void
    {
        $timeZone = new DateTimeZone('Europe/Paris');
        $firstTimestamp = new DateTimeImmutable('2026-03-29 12:00', $timeZone)->getTimestamp();

        [$utcOffsets, $clockChanges] = WallClockTimeResolver::collectUtcOffsetsAndClockChanges($timeZone, $firstTimestamp, $firstTimestamp);

        $this->assertEqualsCanonicalizing([3600, 7200], $utcOffsets);
        $this->assertCount(1, $clockChanges);
        $this->assertSame('2026-03-29T03:00:00+02:00', $clockChanges[0]->format('c'));
    }

    public function testAZoneWithoutTransitionKeepsItsUtcOffset(): void
    {
        $timeZone = new DateTimeZone('CET');
        $this->assertFalse($timeZone->getTransitions());
        $firstTimestamp = new DateTimeImmutable('2026-12-14 07:00', $timeZone)->getTimestamp();

        [$utcOffsets, $clockChanges] = WallClockTimeResolver::collectUtcOffsetsAndClockChanges($timeZone, $firstTimestamp, $firstTimestamp);

        $this->assertSame([3600], $utcOffsets);
        $this->assertSame([], $clockChanges);
    }

    /**
     * America/Toronto jumped from Sunday 30/03/1919 23:30 to Monday 00:30, America/Nuuk from Saturday 28/03/2026 23:00
     * to Sunday 00:00.
     *
     * @return iterable<string, array{string, string, string, ?array{int, int}}>
     */
    public static function skippedMinutesProvider(): iterable
    {
        yield 'clocks going forward' => ['Europe/Paris', '2026-03-29T01:00:00Z', '2026-03-29', [120, 180]];
        yield 'clocks going forward, day before' => ['Europe/Paris', '2026-03-29T01:00:00Z', '2026-03-28', null];
        yield 'clocks going back' => ['Europe/Paris', '2026-10-25T01:00:00Z', '2026-10-25', null];
        yield 'jump ending after midnight, first day' => ['America/Toronto', '1919-03-31T04:30:00Z', '1919-03-30', [1410, 1440]];
        yield 'jump ending after midnight, next day' => ['America/Toronto', '1919-03-31T04:30:00Z', '1919-03-31', [0, 30]];
        yield 'jump ending at midnight, first day' => ['America/Nuuk', '2026-03-29T01:00:00Z', '2026-03-28', [1380, 1440]];
        yield 'jump ending at midnight, next day' => ['America/Nuuk', '2026-03-29T01:00:00Z', '2026-03-29', null];
    }

    /**
     * @param array{int, int}|null $expectedBounds
     */
    #[DataProvider('skippedMinutesProvider')]
    public function testSkippedMinutesBelongToTheCalendarDateThatLosesThem(string $timeZoneName, string $clockChangeAt, string $calendarDate, ?array $expectedBounds): void
    {
        $clockChange = new DateTimeImmutable($clockChangeAt)->setTimezone(new DateTimeZone($timeZoneName));

        $skippedMinutes = WallClockTimeResolver::findSkippedMinutesOnCalendarDate($clockChange, $calendarDate);

        $this->assertSame($expectedBounds, null === $skippedMinutes ? null : [$skippedMinutes->startMinute, $skippedMinutes->endMinute]);
    }

    /**
     * @return list<string>
     */
    private function findFormattedInstants(string $calendarDate, string $timeOfDay): array
    {
        $timeZone = new DateTimeZone('Europe/Paris');
        $dayStartTimestamp = new DateTimeImmutable($calendarDate . ' 12:00', $timeZone)->getTimestamp();
        [$utcOffsets] = WallClockTimeResolver::collectUtcOffsetsAndClockChanges($timeZone, $dayStartTimestamp, $dayStartTimestamp);

        $instants = WallClockTimeResolver::findInstants($calendarDate, $timeOfDay, $utcOffsets, $timeZone);

        return array_map(static fn (DateTimeImmutable $instant): string => $instant->format('c'), $instants);
    }
}
