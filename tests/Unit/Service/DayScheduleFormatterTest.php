<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Model\DaySchedule;
use App\Model\WallClockInterval;
use App\Service\DayScheduleFormatter;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;

class DayScheduleFormatterTest extends TestCase
{
    private DayScheduleFormatter $dayScheduleFormatter;

    protected function setUp(): void
    {
        $this->dayScheduleFormatter = new DayScheduleFormatter();
    }

    public function testAWeekdayWithTwoPeriodsIsDescribedAndPositionedOnTheGrid(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-14', [['08:00', '12:01'], ['14:00', '18:01']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('lun. 14/12', $gridDay['heading']);
        $this->assertSame('lundi 14/12', $gridDay['fullName']);
        $this->assertNull($gridDay['particularDayLabel']);
        $this->assertSame('8h à 12h et 14h à 18h', $gridDay['periodsDescription']);
        $this->assertSame(
            [
                ['label' => '8h à 12h', 'startPercent' => '33.3333', 'lengthPercent' => '16.7361'],
                ['label' => '14h à 18h', 'startPercent' => '58.3333', 'lengthPercent' => '16.7361'],
            ],
            $gridDay['periods'],
        );
    }

    public function testThreePeriodsAreJoinedWithCommasAndAnAnd(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-14', [['06:00', '08:31'], ['10:00', '12:01'], ['14:00', '18:01']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('6h à 8h30, 10h à 12h et 14h à 18h', $gridDay['periodsDescription']);
    }

    public function testADayWithoutPeriodIsClosed(): void
    {
        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$this->buildDaySchedule('2026-12-19', [])]);

        $this->assertSame('sam. 19/12', $gridDay['heading']);
        $this->assertSame('fermé', $gridDay['periodsDescription']);
        $this->assertSame([], $gridDay['periods']);
    }

    public function testADayOpenUntilTheNextDayIsOpenAllDayAndFillsTheTrack(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-20', [['00:00', '24:00']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('dim. 20/12', $gridDay['heading']);
        $this->assertSame('ouvert toute la journée', $gridDay['periodsDescription']);
        $this->assertSame([['label' => '0h à 23h59', 'startPercent' => '0.0000', 'lengthPercent' => '100.0000']], $gridDay['periods']);
    }

    public function testAPeriodStartingAfterMidnightAndOpenUntilTheNextDayIsNotOpenAllDay(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-20', [['06:00', '24:00']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('6h à 23h59', $gridDay['periodsDescription']);
    }

    public function testAHolidayNamesTheParticularDayWithTheDecidingRuleNumber(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-25', [['08:00', '18:01']], 0, 'Noël');

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('Noël, règle 1', $gridDay['particularDayLabel']);
        $this->assertSame(["ven. 25/12, Noël\u{202F}: 8h à 18h (règle 1)"], $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]));
    }

    public function testAnAnnualDateNamesTheParticularDayWithDayAndMonth(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-24', [['08:00', '12:01']], 1, '24/12');

        $this->assertSame(["jeu. 24/12, 24/12\u{202F}: 8h à 12h (règle 2)"], $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]));
    }

    public function testAFullDateNamesTheParticularDayWithDayMonthAndYear(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-24', [], 0, '24/12/2026');

        $this->assertSame(["jeu. 24/12, 24/12/2026\u{202F}: fermé (règle 1)"], $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]));
    }

    public function testAParticularDayWithoutDecidingRuleIsRefused(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-24', [], null, '24/12/2026');

        $this->expectException(LogicException::class);

        $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]);
    }

    public function testAClockChangeDayPositionsTheBlockAtItsDisplayedHour(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-03-29', [['08:00', '18:01']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame([['label' => '8h à 18h', 'startPercent' => '33.3333', 'lengthPercent' => '41.7361']], $gridDay['periods']);
    }

    public function testASlotInsideTheRepeatedAutumnHourIsDescribedAndDrawnOnce(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-10-25', [['02:00', '02:31']], 0, '25/10');

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('2h à 2h30', $gridDay['periodsDescription']);
        $this->assertSame([['label' => '2h à 2h30', 'startPercent' => '8.3333', 'lengthPercent' => '2.1528']], $gridDay['periods']);
        $this->assertSame(["dim. 25/10, 25/10\u{202F}: 2h à 2h30 (règle 1)"], $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]));
    }

    public function testAPeriodRunningAcrossTheAutumnClockChangeIsCutWhereTheClocksGoBack(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-10-25', [['02:00', '02:10'], ['02:30', '03:00']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('2h à 2h09 et 2h30 à 2h59', $gridDay['periodsDescription']);
        $this->assertSame(
            [
                ['label' => '2h à 2h09', 'startPercent' => '8.3333', 'lengthPercent' => '0.6944'],
                ['label' => '2h30 à 2h59', 'startPercent' => '10.4167', 'lengthPercent' => '2.0833'],
            ],
            $gridDay['periods'],
        );
    }

    public function testAPeriodClosedByTheAutumnClockChangeEndsAtItsLastOpenMinute(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-10-25', [['02:30', '06:01']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('2h30 à 6h', $gridDay['periodsDescription']);
        $this->assertSame([['label' => '2h30 à 6h', 'startPercent' => '10.4167', 'lengthPercent' => '14.6528']], $gridDay['periods']);
    }

    public function testAPeriodClosedByTheSpringClockChangeEndsAtItsLastOpenMinute(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-03-29', [['00:00', '02:00']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('0h à 1h59', $gridDay['periodsDescription']);
        $this->assertSame([['label' => '0h à 1h59', 'startPercent' => '0.0000', 'lengthPercent' => '8.3333']], $gridDay['periods']);
    }

    /**
     * @param list<array{string, string}> $wallClockBounds each pair is the first open time of the day and the time after the last open one, 24:00 for the end of the day
     */
    private function buildDaySchedule(string $date, array $wallClockBounds, ?int $decidingRulePosition = null, ?string $particularDayName = null): DaySchedule
    {
        $startOfDay = new DateTimeImmutable($date . ' 00:00', new DateTimeZone('Europe/Paris'));

        $wallClockIntervals = array_map(
            fn (array $bounds): WallClockInterval => new WallClockInterval($this->convertToMinuteOfDay($bounds[0]), $this->convertToMinuteOfDay($bounds[1])),
            $wallClockBounds,
        );

        return new DaySchedule($startOfDay, [], $wallClockIntervals, $decidingRulePosition, $particularDayName);
    }

    private function convertToMinuteOfDay(string $timeOfDay): int
    {
        [$hours, $minutes] = explode(':', $timeOfDay);

        return (int) $hours * 60 + (int) $minutes;
    }
}
