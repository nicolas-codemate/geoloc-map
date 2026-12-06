<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\DayMatcher;
use App\Model\TimeRange;
use App\Model\TimeSlot;
use App\Service\FrenchHolidayCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;

class TimeRangeTest extends TestCase
{
    private FrenchHolidayCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new FrenchHolidayCalculator();
    }

    public function testNormalTimeRangeWithinHours(): void
    {
        $dayMatchers = [DayMatcher::fromString('Monday')];
        $range = new TimeRange($dayMatchers, '09:00', '17:00');

        $mondayMorning = new DatePoint('2025-05-05 10:00:00'); // Monday 10:00
        $mondayEvening = new DatePoint('2025-05-05 18:00:00'); // Monday 18:00

        $this->assertTrue($range->appliesTo($mondayMorning, $this->calculator));
        $this->assertTrue($range->isOpen($mondayMorning));
        
        $this->assertTrue($range->appliesTo($mondayEvening, $this->calculator));
        $this->assertFalse($range->isOpen($mondayEvening));
    }

    public function testClosedKeyword(): void
    {
        $dayMatchers = [DayMatcher::fromString('labor_day')];
        $range = new TimeRange($dayMatchers, 'closed');

        $laborDay = new DatePoint('2025-05-01 10:00:00');
        
        $this->assertTrue($range->appliesTo($laborDay, $this->calculator));
        $this->assertFalse($range->isOpen($laborDay));
    }

    public function testOpenKeyword(): void
    {
        $dayMatchers = [DayMatcher::fromString('Saturday')];
        $range = new TimeRange($dayMatchers, 'open');

        $saturdayNight = new DatePoint('2025-05-03 23:00:00'); // Saturday 23:00
        
        $this->assertTrue($range->appliesTo($saturdayNight, $this->calculator));
        $this->assertTrue($range->isOpen($saturdayNight));
    }

    public function testDoesNotApplyToDifferentDay(): void
    {
        $dayMatchers = [DayMatcher::fromString('Monday')];
        $range = new TimeRange($dayMatchers, '09:00', '17:00');

        $tuesday = new DatePoint('2025-05-06 10:00:00'); // Tuesday
        
        $this->assertFalse($range->appliesTo($tuesday, $this->calculator));
    }

    public function testMultipleDayMatchers(): void
    {
        $dayMatchers = [
            DayMatcher::fromString('Monday'),
            DayMatcher::fromString('Tuesday'),
            DayMatcher::fromString('Wednesday'),
        ];
        $range = new TimeRange($dayMatchers, '09:00', '17:00');

        $monday = new DatePoint('2025-05-05 10:00:00');
        $tuesday = new DatePoint('2025-05-06 10:00:00');
        $thursday = new DatePoint('2025-05-08 10:00:00');
        
        $this->assertTrue($range->appliesTo($monday, $this->calculator));
        $this->assertTrue($range->appliesTo($tuesday, $this->calculator));
        $this->assertFalse($range->appliesTo($thursday, $this->calculator));
    }

    public function testBoundaryTimes(): void
    {
        $dayMatchers = [DayMatcher::fromString('Monday')];
        $range = new TimeRange($dayMatchers, '09:00', '17:00');

        $exactStart = new DatePoint('2025-05-05 09:00:00');
        $exactEnd = new DatePoint('2025-05-05 17:00:00');
        $beforeStart = new DatePoint('2025-05-05 08:59:00');
        $afterEnd = new DatePoint('2025-05-05 17:01:00');
        
        $this->assertTrue($range->isOpen($exactStart));
        $this->assertTrue($range->isOpen($exactEnd));
        $this->assertFalse($range->isOpen($beforeStart));
        $this->assertFalse($range->isOpen($afterEnd));
    }

    public function testStateChangeTimesOfASingleSlotAreItsStartAndTheMinuteAfterItsEnd(): void
    {
        $range = new TimeRange([DayMatcher::fromString('Monday')], '08:00', '18:00');

        $this->assertSame(['08:00', '18:01'], $range->getStateChangeTimesOfDay());
    }

    public function testStateChangeTimesOfSeveralSlotsListEachSlot(): void
    {
        $range = new TimeRange(
            [DayMatcher::fromString('Monday')],
            timeSlots: [new TimeSlot('08:00', '12:00'), new TimeSlot('14:00', '18:00')],
        );

        $this->assertSame(['08:00', '12:01', '14:00', '18:01'], $range->getStateChangeTimesOfDay());
    }

    public function testStateChangeTimesOfASlotEndingAtTheLastMinuteOfTheDayHaveNoClosingTime(): void
    {
        $range = new TimeRange([DayMatcher::fromString('Monday')], '10:00', '23:59');

        $this->assertSame(['10:00'], $range->getStateChangeTimesOfDay());
    }

    public function testStateChangeTimesOfLegacyKeywordsAreEmpty(): void
    {
        $this->assertSame([], (new TimeRange([DayMatcher::fromString('Monday')], 'open'))->getStateChangeTimesOfDay());
        $this->assertSame([], (new TimeRange([DayMatcher::fromString('Monday')], 'closed'))->getStateChangeTimesOfDay());
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function importedBoundsNotInHoursAndMinutesProvider(): iterable
    {
        yield 'end 24:00 never closes within the day' => ['08:00', '24:00', ['08:00']];
        yield 'end 18h00 closes once every 18:xx minute has passed' => ['08:00', '18h00', ['08:00', '19:00']];
        yield 'bounds with seconds flip one minute late' => ['08:00:00', '18:00:00', ['08:01', '18:01']];
    }

    /**
     * @param list<string> $expectedStateChangeTimes
     */
    #[DataProvider('importedBoundsNotInHoursAndMinutesProvider')]
    public function testStateChangeTimesOfImportedBoundsAreTheMinutesWhereIsOpenFlips(
        string $startTime,
        string $endTime,
        array $expectedStateChangeTimes,
    ): void {
        $range = new TimeRange([DayMatcher::fromString('Monday')], $startTime, $endTime);

        $this->assertSame($expectedStateChangeTimes, $range->getStateChangeTimesOfDay());

        foreach ($expectedStateChangeTimes as $stateChangeTime) {
            $minuteBefore = new DatePoint('2025-06-16 ' . $stateChangeTime)->modify('-1 minute');
            $this->assertNotSame($range->isOpen($minuteBefore), $range->isOpen(new DatePoint('2025-06-16 ' . $stateChangeTime)));
        }
    }
}
