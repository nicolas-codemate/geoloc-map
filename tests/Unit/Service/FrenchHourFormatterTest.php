<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\FrenchHourFormatter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FrenchHourFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pivotTimeProvider(): iterable
    {
        yield 'full hour' => ['08:00', '8h'];
        yield 'hour and minutes' => ['08:30', '8h30'];
        yield 'two digit hour' => ['14:05', '14h05'];
        yield 'midnight' => ['00:00', '0h'];
        yield 'last minute of the day' => ['23:59', '23h59'];
        yield 'not a time' => ['abc', 'abc'];
        yield 'empty value' => ['', ''];
        yield 'time without leading zero' => ['8:30', '8:30'];
        yield 'time already in French' => ['8h30', '8h30'];
    }

    #[DataProvider('pivotTimeProvider')]
    public function testItFormatsAPivotTimeInFrench(string $pivotTime, string $expectedFrenchTime): void
    {
        $this->assertSame($expectedFrenchTime, FrenchHourFormatter::formatPivotTime($pivotTime));
    }

    public function testItFormatsTheHourOfAnInstantAndDropsItsSeconds(): void
    {
        $this->assertSame('17h', FrenchHourFormatter::formatInstant(new DateTimeImmutable('2026-12-12 17:00:42')));
        $this->assertSame('9h05', FrenchHourFormatter::formatInstant(new DateTimeImmutable('2026-12-12 09:05:00')));
    }
}
