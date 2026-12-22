<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\TimeRulesWeekNavigation;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TimeRulesWeekNavigationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function currentWeekProvider(): iterable
    {
        yield 'Monday at midnight' => ['2025-12-22 00:00:00', '2025-12-22'];
        yield 'Saturday evening' => ['2025-12-27 23:59:59', '2025-12-22'];
        yield 'Sunday already shows the next week' => ['2025-12-28 00:00:00', '2025-12-29'];
        yield 'Sunday of the spring clock change' => ['2026-03-29 12:00:00', '2026-03-30'];
    }

    #[DataProvider('currentWeekProvider')]
    public function testWithoutARequestedDayTheCurrentWeekIsShown(string $now, string $expectedMonday): void
    {
        $weekNavigation = TimeRulesWeekNavigation::forRequestedDay('', $this->at($now));

        $this->assertEquals($this->at($expectedMonday), $weekNavigation->mondayOfShownWeek);
        $this->assertSame($expectedMonday, $weekNavigation->getShownMonday());
        $this->assertTrue($weekNavigation->isCurrentWeek());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dayOfTheLastWeekOfDecemberProvider(): iterable
    {
        yield 'Monday' => ['2025-12-29'];
        yield 'Wednesday' => ['2025-12-31'];
        yield 'Sunday' => ['2026-01-04'];
    }

    #[DataProvider('dayOfTheLastWeekOfDecemberProvider')]
    public function testAnyDayOfAWeekShowsThatWeekBetweenItsNeighbours(string $requestedDay): void
    {
        $weekNavigation = TimeRulesWeekNavigation::forRequestedDay($requestedDay, $this->at('2025-12-22 10:00:00'));

        $this->assertEquals($this->at('2025-12-29'), $weekNavigation->mondayOfShownWeek);
        $this->assertSame('2025-12-29', $weekNavigation->getShownMonday());
        $this->assertSame('2025-12-22', $weekNavigation->getPreviousMonday());
        $this->assertSame('2026-01-05', $weekNavigation->getNextMonday());
        $this->assertFalse($weekNavigation->isCurrentWeek());
    }

    public function testTheShowableWeeksGoFromOneYearBeforeToOneYearAfterTheCurrentWeek(): void
    {
        $now = $this->at('2025-12-22 10:00:00');

        $firstWeek = TimeRulesWeekNavigation::forRequestedDay('2024-12-23', $now);
        $lastWeek = TimeRulesWeekNavigation::forRequestedDay('2026-12-27', $now);

        $this->assertSame('2024-12-23', $firstWeek->getShownMonday());
        $this->assertNull($firstWeek->getPreviousMonday());
        $this->assertSame('2024-12-30', $firstWeek->getNextMonday());
        $this->assertSame('2026-12-21', $lastWeek->getShownMonday());
        $this->assertSame('2026-12-14', $lastWeek->getPreviousMonday());
        $this->assertNull($lastWeek->getNextMonday());
        $this->assertSame('2024-12-23', TimeRulesWeekNavigation::forRequestedDay('2024-12-30', $now)->getPreviousMonday());
        $this->assertSame('2026-12-21', TimeRulesWeekNavigation::forRequestedDay('2026-12-14', $now)->getNextMonday());
        $this->assertSame('2024-12-23', $firstWeek->getEarliestDay());
        $this->assertSame('2026-12-27', $firstWeek->getLatestDay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableDayProvider(): iterable
    {
        yield 'not a date' => ['abc'];
        yield 'a day that does not exist' => ['2025-02-30'];
        yield 'a date with a time' => ['2025-12-31 10:00'];
        yield 'a date without its leading zeros' => ['2026-1-5'];
        yield 'a date followed by a null byte' => ["2025-12-31\0"];
        yield 'the day before the first showable week' => ['2024-12-22'];
        yield 'the day after the last showable week' => ['2026-12-28'];
    }

    #[DataProvider('unusableDayProvider')]
    public function testAnUnusableDayShowsTheCurrentWeek(string $requestedDay): void
    {
        $weekNavigation = TimeRulesWeekNavigation::forRequestedDay($requestedDay, $this->at('2025-12-22 10:00:00'));

        $this->assertSame('2025-12-22', $weekNavigation->getShownMonday());
        $this->assertTrue($weekNavigation->isCurrentWeek());
    }

    private function at(string $dateTime): DateTimeImmutable
    {
        return new DateTimeImmutable($dateTime, new DateTimeZone('Europe/Paris'));
    }
}
