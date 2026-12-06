<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Exception\InvalidTimeRangeException;
use App\Model\TimeSlot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TimeSlotTest extends TestCase
{
    public function testValidSlotPassesValidation(): void
    {
        $timeSlot = new TimeSlot('08:00', '12:00');

        $timeSlot->assertValid();

        $this->assertSame('08:00 - 12:00', (string) $timeSlot);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTimeSlotProvider(): iterable
    {
        yield 'hour without leading zero' => ['8:00', '12:00'];
        yield 'hour 24' => ['08:00', '24:00'];
        yield 'minutes 60' => ['08:00', '12:60'];
        yield 'keyword closed' => ['closed', '12:00'];
        yield 'keyword open' => ['08:00', 'open'];
        yield 'start equal to end' => ['08:00', '08:00'];
        yield 'start after end' => ['18:00', '08:00'];
    }

    #[DataProvider('invalidTimeSlotProvider')]
    public function testInvalidSlotIsRefused(string $startTime, string $endTime): void
    {
        $this->expectException(InvalidTimeRangeException::class);

        (new TimeSlot($startTime, $endTime))->assertValid();
    }

    public function testContainsIncludesBothBounds(): void
    {
        $timeSlot = new TimeSlot('08:00', '12:00');

        $this->assertTrue($timeSlot->contains('08:00'));
        $this->assertTrue($timeSlot->contains('12:00'));
        $this->assertFalse($timeSlot->contains('07:59'));
        $this->assertFalse($timeSlot->contains('12:01'));
    }

    /**
     * @return iterable<string, array{TimeSlot, TimeSlot, bool}>
     */
    public static function overlapProvider(): iterable
    {
        yield 'crossing' => [new TimeSlot('08:00', '12:00'), new TimeSlot('11:00', '13:00'), true];
        yield 'touching' => [new TimeSlot('08:00', '12:00'), new TimeSlot('12:00', '14:00'), true];
        yield 'contained' => [new TimeSlot('08:00', '18:00'), new TimeSlot('10:00', '12:00'), true];
        yield 'apart' => [new TimeSlot('08:00', '12:00'), new TimeSlot('14:00', '18:00'), false];
    }

    #[DataProvider('overlapProvider')]
    public function testOverlaps(TimeSlot $first, TimeSlot $second, bool $expectedOverlap): void
    {
        $this->assertSame($expectedOverlap, $first->overlaps($second));
        $this->assertSame($expectedOverlap, $second->overlaps($first));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function timeProvider(): iterable
    {
        yield 'midnight' => ['00:00', true];
        yield 'last minute of the day' => ['23:59', true];
        yield 'hour 24' => ['24:00', false];
        yield 'minutes 60' => ['12:60', false];
        yield 'hour without leading zero' => ['8:00', false];
        yield 'empty' => ['', false];
        yield 'seconds' => ['08:00:00', false];
    }

    #[DataProvider('timeProvider')]
    public function testIsValidTime(string $time, bool $expectedValid): void
    {
        $this->assertSame($expectedValid, TimeSlot::isValidTime($time));
    }
}
