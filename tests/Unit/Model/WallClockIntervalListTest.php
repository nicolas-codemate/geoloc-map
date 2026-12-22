<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\WallClockInterval;
use App\Model\WallClockIntervalList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WallClockIntervalListTest extends TestCase
{
    /**
     * @return iterable<string, array{list<array{int, int}>, list<array{int, int}>}>
     */
    public static function intervalsToMergeProvider(): iterable
    {
        yield 'no interval' => [[], []];
        yield 'overlapping' => [[[480, 720], [600, 900]], [[480, 900]]];
        yield 'one inside the other' => [[[480, 900], [600, 720]], [[480, 900]]];
        yield 'touching' => [[[480, 720], [720, 900]], [[480, 900]]];
        yield 'one closed minute apart' => [[[480, 720], [721, 900]], [[480, 720], [721, 900]]];
        yield 'unsorted' => [[[840, 1080], [480, 720]], [[480, 720], [840, 1080]]];
        yield 'unsorted and touching' => [[[840, 1080], [480, 720], [720, 840]], [[480, 1080]]];
    }

    /**
     * @param list<array{int, int}> $bounds
     * @param list<array{int, int}> $expectedBounds
     */
    #[DataProvider('intervalsToMergeProvider')]
    public function testIntervalsAreSortedAndTheOverlappingOrTouchingOnesMerged(array $bounds, array $expectedBounds): void
    {
        $this->assertSame($expectedBounds, $this->listBounds($this->buildList($bounds)));
    }

    /**
     * @return iterable<string, array{list<array{int, int}>, list<array{int, int}>, list<array{int, int}>}>
     */
    public static function skippedMinutesProvider(): iterable
    {
        yield 'closed around the jump' => [[[130, 160]], [[120, 180]], []];
        yield 'open before the jump only' => [[[30, 136]], [[120, 180]], [[30, 120]]];
        yield 'open after the jump only' => [[[150, 601]], [[120, 180]], [[180, 601]]];
        yield 'open on both sides of the jump' => [[[60, 131], [160, 1081]], [[120, 180]], [[60, 1081]]];
        yield 'opening one minute before the jump' => [[[119, 1081]], [[120, 180]], [[119, 1081]]];
        yield 'jump ending after midnight, first day open when the clocks jump' => [[[600, 1420]], [[1410, 1440]], [[600, 1440]]];
        yield 'jump ending after midnight, first day closed when the clocks jump' => [[[1410, 1440]], [[1410, 1440]], []];
        yield 'jump ending after midnight, next day' => [[[0, 720]], [[0, 30]], [[30, 720]]];
        yield 'two jumps on one day, open all day' => [[[0, 1440]], [[120, 180], [600, 660]], [[0, 1440]]];
        yield 'two jumps on one day, one slot starting in the first and ending in the second' => [[[150, 630]], [[120, 180], [600, 660]], [[180, 600]]];
        yield 'two jumps on one day, one slot inside each' => [[[130, 160], [610, 650]], [[120, 180], [600, 660]], []];
    }

    /**
     * @param list<array{int, int}> $bounds
     * @param list<array{int, int}> $boundsOfSkippedMinutes
     * @param list<array{int, int}> $expectedBounds
     */
    #[DataProvider('skippedMinutesProvider')]
    public function testSkippedMinutesAreRemovedUnlessTheDayIsOpenOnBothSides(array $bounds, array $boundsOfSkippedMinutes, array $expectedBounds): void
    {
        $initialList = $this->buildList($bounds);

        $wallClockIntervalList = $initialList;
        foreach ($boundsOfSkippedMinutes as [$firstSkippedMinute, $firstMinuteAfterTheJump]) {
            $wallClockIntervalList = $wallClockIntervalList->applySkippedMinutes(new WallClockInterval($firstSkippedMinute, $firstMinuteAfterTheJump));
        }

        $this->assertSame($expectedBounds, $this->listBounds($wallClockIntervalList));
        $this->assertSame($bounds, $this->listBounds($initialList));
    }

    /**
     * @param list<array{int, int}> $bounds
     */
    private function buildList(array $bounds): WallClockIntervalList
    {
        return new WallClockIntervalList(array_map(
            static fn (array $intervalBounds): WallClockInterval => new WallClockInterval(...$intervalBounds),
            $bounds,
        ));
    }

    /**
     * @return list<array{int, int}>
     */
    private function listBounds(WallClockIntervalList $wallClockIntervalList): array
    {
        return array_map(
            static fn (WallClockInterval $wallClockInterval): array => [$wallClockInterval->startMinute, $wallClockInterval->endMinute],
            $wallClockIntervalList->wallClockIntervals,
        );
    }
}
