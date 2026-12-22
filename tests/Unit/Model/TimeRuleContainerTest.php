<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\DayMatcher;
use App\Model\TimeRule;
use App\Model\TimeRuleContainer;
use App\Service\FrenchHolidayCalculator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;

class TimeRuleContainerTest extends TestCase
{
    private FrenchHolidayCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new FrenchHolidayCalculator();
    }

    public function testEmptyContainerReturnsTrue(): void
    {
        $container = new TimeRuleContainer($this->calculator);
        $anyDate = new DatePoint('2025-05-05 10:00:00');
        
        $this->assertTrue($container->matches($anyDate));
    }

    public function testFirstMatchWinsPriority(): void
    {
        // Rule 1: Bastille Day is open 10:00-14:00
        $bastilleDayMatchers = [DayMatcher::fromString('bastille_day')];
        $bastilleDayRange = TimeRule::fromStartTimeAndEndTime($bastilleDayMatchers, '10:00', '14:00');

        // Rule 2: All holidays are closed
        $allHolidaysMatchers = [DayMatcher::fromString('french_holidays')];
        $allHolidaysClosed = TimeRule::fromStartTimeAndEndTime($allHolidaysMatchers, 'closed');

        // Bastille Day should match first rule (open 10:00-14:00)
        $container = new TimeRuleContainer(
            $this->calculator,
            [
                $bastilleDayRange,
                $allHolidaysClosed,
            ],
        );

        $bastilleDayMorning = new DatePoint('2025-07-14 11:00:00');
        $bastilleDayEvening = new DatePoint('2025-07-14 15:00:00');
        
        $this->assertTrue($container->matches($bastilleDayMorning)); // Within 10-14
        $this->assertFalse($container->matches($bastilleDayEvening)); // Outside 10-14, but rule matched
    }

    public function testFirstMatchWinsEvenWhenAMoreSpecificRuleFollows(): void
    {
        $container = new TimeRuleContainer(
            $this->calculator,
            [
                TimeRule::fromStartTimeAndEndTime([DayMatcher::fromString('french_holidays')], 'closed'),
                TimeRule::fromStartTimeAndEndTime([DayMatcher::fromString('bastille_day')], '10:00', '14:00'),
            ],
        );

        $this->assertFalse($container->matches(new DatePoint('2025-07-14 11:00:00')));
    }

    public function testSecondRuleMatchesWhenFirstDoesNot(): void
    {
        $bastilleDayMatchers = [DayMatcher::fromString('bastille_day')];
        $bastilleDayRange = TimeRule::fromStartTimeAndEndTime($bastilleDayMatchers, '10:00', '14:00');

        $allHolidaysMatchers = [DayMatcher::fromString('french_holidays')];
        $allHolidaysClosed = TimeRule::fromStartTimeAndEndTime($allHolidaysMatchers, 'closed');

        $container = new TimeRuleContainer(
            $this->calculator,
            [
                $bastilleDayRange,
                $allHolidaysClosed,
            ],
        );

        // Labor Day (not Bastille Day) should match second rule (closed)
        $laborDay = new DatePoint('2025-05-01 11:00:00');
        
        $this->assertFalse($container->matches($laborDay));
    }

    public function testComplexScenario(): void
    {
        // Rule 1: Bastille Day open 10:00-14:00
        $bastilleDayRange = TimeRule::fromStartTimeAndEndTime(
            [DayMatcher::fromString('bastille_day')],
            '10:00',
            '14:00'
        );

        // Rule 2: All holidays closed
        $allHolidaysClosed = TimeRule::fromStartTimeAndEndTime(
            [DayMatcher::fromString('french_holidays')],
            'closed'
        );

        // Rule 3: Weekdays 08:00-18:00
        $weekdaysRange = TimeRule::fromStartTimeAndEndTime(
            [
                DayMatcher::fromString('Monday'),
                DayMatcher::fromString('Tuesday'),
                DayMatcher::fromString('Wednesday'),
                DayMatcher::fromString('Thursday'),
                DayMatcher::fromString('Friday'),
            ],
            '08:00',
            '18:00'
        );

        // Rule 4: Weekends closed
        $weekendClosed = TimeRule::fromStartTimeAndEndTime(
            [
                DayMatcher::fromString('Saturday'),
                DayMatcher::fromString('Sunday'),
            ],
            'closed'
        );

        $container = new TimeRuleContainer(
            $this->calculator,
            [
                $bastilleDayRange,
                $allHolidaysClosed,
                $weekdaysRange,
                $weekendClosed,
            ],
        );

        // Bastille Day (Monday) 11:00 -> Rule 1 matches -> open
        $bastilleDay = new DatePoint('2025-07-14 11:00:00');
        $this->assertTrue($container->matches($bastilleDay));

        // Labor Day (Thursday) 10:00 -> Rule 2 matches -> closed
        $laborDay = new DatePoint('2025-05-01 10:00:00');
        $this->assertFalse($container->matches($laborDay));

        // Regular Tuesday 10:00 -> Rule 3 matches -> open
        $tuesday = new DatePoint('2025-05-06 10:00:00');
        $this->assertTrue($container->matches($tuesday));

        // Regular Tuesday 19:00 -> Rule 3 matches but outside hours -> closed
        $tuesdayEvening = new DatePoint('2025-05-06 19:00:00');
        $this->assertFalse($container->matches($tuesdayEvening));

        // Saturday 10:00 -> Rule 4 matches -> closed
        $saturday = new DatePoint('2025-05-03 10:00:00');
        $this->assertFalse($container->matches($saturday));
    }

    public function testNoMatchReturnsClosedByDefault(): void
    {
        $weekdaysRange = TimeRule::fromStartTimeAndEndTime(
            [DayMatcher::fromString('Monday')],
            '09:00',
            '17:00'
        );

        $container = new TimeRuleContainer($this->calculator, [$weekdaysRange]);

        // Tuesday does not match Monday rule -> closed
        $tuesday = new DatePoint('2025-05-06 10:00:00');
        $this->assertFalse($container->matches($tuesday));
    }

    public function testOpenKeywordReturnsTrue(): void
    {
        $weekendsOpen = TimeRule::fromStartTimeAndEndTime(
            [
                DayMatcher::fromString('Saturday'),
                DayMatcher::fromString('Sunday'),
            ],
            'open'
        );

        $container = new TimeRuleContainer($this->calculator, [$weekendsOpen]);

        $saturdayMidnight = new DatePoint('2025-05-03 00:00:00');
        $this->assertTrue($container->matches($saturdayMidnight));
    }

    public function testFindDecidingTimeRuleReturnsTheFirstRangeThatAppliesEvenWhenItIsClosed(): void
    {
        $bastilleDayRange = TimeRule::fromStartTimeAndEndTime([DayMatcher::fromString('bastille_day')], '10:00', '14:00');
        $allHolidaysClosed = TimeRule::fromStartTimeAndEndTime([DayMatcher::fromString('french_holidays')], 'closed');
        $container = new TimeRuleContainer($this->calculator, [$bastilleDayRange, $allHolidaysClosed]);

        $this->assertSame($bastilleDayRange, $container->findDecidingTimeRule(new DatePoint('2025-07-14 18:00:00')));
        $this->assertSame($allHolidaysClosed, $container->findDecidingTimeRule(new DatePoint('2025-05-01 10:00:00')));
    }

    public function testFindDecidingTimeRuleReturnsNullWhenNoRangeApplies(): void
    {
        $mondayRange = TimeRule::fromStartTimeAndEndTime([DayMatcher::fromString('Monday')], '09:00', '17:00');
        $container = new TimeRuleContainer($this->calculator, [$mondayRange]);

        $this->assertNull($container->findDecidingTimeRule(new DatePoint('2025-05-06 10:00:00')));
        $this->assertNull((new TimeRuleContainer($this->calculator))->findDecidingTimeRule(new DatePoint('2025-05-06 10:00:00')));
    }

    public function testARuleKeepsItsPositionAfterASkippedRule(): void
    {
        $mondayRange = TimeRule::fromStartTimeAndEndTime([DayMatcher::fromString('Monday')], '09:00', '17:00');
        $container = new TimeRuleContainer($this->calculator, [1 => $mondayRange]);

        $this->assertSame([1 => $mondayRange], $container->getTimeRules());
        $this->assertSame($mondayRange, $container->findDecidingTimeRule(new DatePoint('2025-05-05 10:00:00')));
        $this->assertSame(1, $container->findDecidingRulePosition(new DatePoint('2025-05-05 10:00:00')));
        $this->assertNull($container->findDecidingRulePosition(new DatePoint('2025-05-06 10:00:00')));
    }
}
