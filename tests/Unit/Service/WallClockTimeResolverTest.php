<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\WallClockTimeResolver;
use DateTimeImmutable;
use DateTimeZone;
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
