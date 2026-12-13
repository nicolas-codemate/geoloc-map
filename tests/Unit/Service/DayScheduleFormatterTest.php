<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Model\DayMatcher;
use App\Model\DaySchedule;
use App\Model\OpeningPeriod;
use App\Service\DayScheduleFormatter;
use App\Service\FrenchHolidayCalculator;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;

class DayScheduleFormatterTest extends TestCase
{
    private DayScheduleFormatter $dayScheduleFormatter;

    protected function setUp(): void
    {
        $this->dayScheduleFormatter = new DayScheduleFormatter(new FrenchHolidayCalculator());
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
        $daySchedule = $this->buildDaySchedule('2026-12-20', [['00:00', '2026-12-21 00:00']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('dim. 20/12', $gridDay['heading']);
        $this->assertSame('ouvert toute la journée', $gridDay['periodsDescription']);
        $this->assertSame([['label' => '0h à 23h59', 'startPercent' => '0.0000', 'lengthPercent' => '100.0000']], $gridDay['periods']);
    }

    public function testAPeriodStartingAfterMidnightAndOpenUntilTheNextDayIsNotOpenAllDay(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-20', [['06:00', '2026-12-21 00:00']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('6h à 23h59', $gridDay['periodsDescription']);
    }

    public function testAHolidayNamesTheParticularDayWithTheDecidingRuleNumber(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-25', [['08:00', '18:01']], 0, 'french_holidays');

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('Noël, règle 1', $gridDay['particularDayLabel']);
        $this->assertSame(["ven. 25/12, Noël\u{202F}: 8h à 18h (règle 1)"], $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]));
    }

    public function testAnAnnualDateNamesTheParticularDayWithDayAndMonth(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-24', [['08:00', '12:01']], 1, '12-24');

        $this->assertSame(["jeu. 24/12, 24/12\u{202F}: 8h à 12h (règle 2)"], $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]));
    }

    public function testAFullDateNamesTheParticularDayWithDayMonthAndYear(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-24', [], 0, '2026-12-24');

        $this->assertSame(["jeu. 24/12, 24/12/2026\u{202F}: fermé (règle 1)"], $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]));
    }

    public function testAParticularDayWithoutDecidingRuleIsRefused(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-12-24', [], null, '2026-12-24');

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
        $daySchedule = $this->buildDaySchedule('2026-10-25', [
            ['2026-10-25T02:00:00+02:00', '2026-10-25T02:31:00+02:00'],
            ['2026-10-25T02:00:00+01:00', '2026-10-25T02:31:00+01:00'],
        ], 0, '10-25');

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('2h à 2h30', $gridDay['periodsDescription']);
        $this->assertSame([['label' => '2h à 2h30', 'startPercent' => '8.3333', 'lengthPercent' => '2.1528']], $gridDay['periods']);
        $this->assertSame(["dim. 25/10, 25/10\u{202F}: 2h à 2h30 (règle 1)"], $this->dayScheduleFormatter->buildParticularDayLines([$daySchedule]));
    }

    public function testAPeriodRunningAcrossTheAutumnClockChangeIsCutWhereTheClocksGoBack(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-10-25', [
            ['2026-10-25T02:00:00+02:00', '2026-10-25T02:10:00+02:00'],
            ['2026-10-25T02:30:00+02:00', '2026-10-25T02:10:00+01:00'],
            ['2026-10-25T02:30:00+01:00', '2026-10-25T03:00:00+01:00'],
        ]);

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
        $daySchedule = $this->buildDaySchedule('2026-10-25', [
            ['2026-10-25T02:30:00+02:00', '2026-10-25T02:00:00+01:00'],
            ['2026-10-25T02:30:00+01:00', '2026-10-25T06:01:00+01:00'],
        ]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('2h30 à 6h', $gridDay['periodsDescription']);
        $this->assertSame([['label' => '2h30 à 6h', 'startPercent' => '10.4167', 'lengthPercent' => '14.6528']], $gridDay['periods']);
    }

    public function testAPeriodClosedByTheSpringClockChangeEndsAtItsLastOpenMinute(): void
    {
        $daySchedule = $this->buildDaySchedule('2026-03-29', [['2026-03-29T00:00:00+01:00', '2026-03-29T03:00:00+02:00']]);

        [$gridDay] = $this->dayScheduleFormatter->buildGridDays([$daySchedule]);

        $this->assertSame('0h à 1h59', $gridDay['periodsDescription']);
        $this->assertSame([['label' => '0h à 1h59', 'startPercent' => '0.0000', 'lengthPercent' => '8.3333']], $gridDay['periods']);
    }

    /**
     * @param list<array{string, string}> $periodBounds each bound is a time of the day, or a full date and time, with its UTC offset on a clock change day
     */
    private function buildDaySchedule(string $date, array $periodBounds, ?int $decidingRulePosition = null, ?string $particularDay = null): DaySchedule
    {
        $timeZone = new DateTimeZone('Europe/Paris');
        $startOfDay = new DateTimeImmutable($date . ' 00:00', $timeZone);

        $openingPeriods = array_map(
            fn (array $bounds): OpeningPeriod => new OpeningPeriod($this->parseBound($date, $bounds[0], $timeZone), $this->parseBound($date, $bounds[1], $timeZone)),
            $periodBounds,
        );

        return new DaySchedule(
            $startOfDay,
            $openingPeriods,
            $decidingRulePosition,
            null === $particularDay ? null : DayMatcher::fromString($particularDay),
        );
    }

    private function parseBound(string $date, string $bound, DateTimeZone $timeZone): DateTimeImmutable
    {
        $isTimeOfDayOnly = 5 === strlen($bound);

        return new DateTimeImmutable($isTimeOfDayOnly ? $date . ' ' . $bound : $bound, $timeZone)->setTimezone($timeZone);
    }
}
