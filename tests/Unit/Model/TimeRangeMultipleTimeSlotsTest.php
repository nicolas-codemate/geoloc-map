<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Exception\InvalidTimeRangeException;
use App\Model\DayMatcher;
use App\Model\TimeRange;
use App\Model\TimeRangeContainer;
use App\Model\TimeSlot;
use App\Service\FrenchHolidayCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;

class TimeRangeMultipleTimeSlotsTest extends TestCase
{
    private const string MONDAY = '2025-05-05';

    private function buildMondayRangeWithMorningAndAfternoon(): TimeRange
    {
        return TimeRange::fromTimeSlots(
            [DayMatcher::fromString('Monday')],
            [new TimeSlot('08:00', '12:00'), new TimeSlot('14:00', '18:00')],
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mondayTimeProvider(): iterable
    {
        yield '08:00 morning start' => ['08:00', true];
        yield '12:00 morning end' => ['12:00', true];
        yield '14:00 afternoon start' => ['14:00', true];
        yield '18:00 afternoon end' => ['18:00', true];
        yield '07:59 before morning' => ['07:59', false];
        yield '12:01 after morning' => ['12:01', false];
        yield '13:59 before afternoon' => ['13:59', false];
        yield '18:01 after afternoon' => ['18:01', false];
    }

    #[DataProvider('mondayTimeProvider')]
    public function testIsOpenOnlyInsideOneOfTheSlots(string $time, bool $expectedOpen): void
    {
        $range = $this->buildMondayRangeWithMorningAndAfternoon();

        $this->assertSame($expectedOpen, $range->isOpen(new DatePoint(self::MONDAY . ' ' . $time)));
    }

    public function testEmptySlotListIsRefused(): void
    {
        $this->expectException(InvalidTimeRangeException::class);

        TimeRange::fromTimeSlots([DayMatcher::fromString('Monday')], []);
    }

    public function testInvalidSlotIsRefused(): void
    {
        $this->expectException(InvalidTimeRangeException::class);

        new TimeSlot('18:00', '08:00');
    }

    public function testOverlappingSlotsAreRefused(): void
    {
        $this->expectException(InvalidTimeRangeException::class);

        TimeRange::fromTimeSlots(
            [DayMatcher::fromString('Monday')],
            [new TimeSlot('08:00', '12:00'), new TimeSlot('12:00', '14:00')],
        );
    }

    public function testToStringOfLegacyAndSlotForms(): void
    {
        $legacyRange = TimeRange::fromStartTimeAndEndTime([DayMatcher::fromString('Monday')], '09:00', '17:00');
        $closedRange = TimeRange::fromStartTimeAndEndTime([DayMatcher::fromString('labor_day')], 'closed');

        $this->assertSame('TimeRange: Monday, 09:00 - 17:00', (string) $legacyRange);
        $this->assertSame('TimeRange: labor_day, closed', (string) $closedRange);
        $this->assertSame(
            'TimeRange: Monday, 08:00 - 12:00, 14:00 - 18:00',
            (string) $this->buildMondayRangeWithMorningAndAfternoon(),
        );
    }

    public function testClosedHolidayRuleBeforeSlotRuleStaysClosed(): void
    {
        $calculator = new FrenchHolidayCalculator();
        $container = new TimeRangeContainer(
            $calculator,
            TimeRange::fromStartTimeAndEndTime([DayMatcher::fromString('french_holidays')], 'closed'),
            TimeRange::fromTimeSlots(
                [DayMatcher::fromString('Thursday'), DayMatcher::fromString('Friday')],
                [new TimeSlot('08:00', '12:00'), new TimeSlot('14:00', '18:00')],
            ),
        );

        $this->assertFalse($container->matches(new DatePoint('2025-05-01 09:00')), 'Labor day, a Thursday');
        $this->assertTrue($container->matches(new DatePoint('2025-05-02 09:00')), 'Friday');
    }
}
