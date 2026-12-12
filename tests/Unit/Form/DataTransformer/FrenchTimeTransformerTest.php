<?php

declare(strict_types=1);

namespace App\Tests\Unit\Form\DataTransformer;

use App\Form\DataTransformer\FrenchTimeTransformer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FrenchTimeTransformerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function readableTimeProvider(): iterable
    {
        yield 'hours only' => ['8', '08:00'];
        yield 'hours with h' => ['8h', '08:00'];
        yield 'hours with an upper case H' => ['8H', '08:00'];
        yield 'hours and minutes with h' => ['8h30', '08:30'];
        yield 'hours with h and surrounding spaces' => [' 9h ', '09:00'];
        yield 'hours and minutes with a colon' => ['8:00', '08:00'];
        yield 'already in the HH:MM format' => ['08:00', '08:00'];
        yield 'four digits' => ['0830', '08:30'];
        yield 'three digits' => ['830', '08:30'];
        yield 'two digit hours with h and minutes' => ['17h45', '17:45'];
        yield 'the last minute of the day' => ['23:59', '23:59'];
        yield 'midnight' => ['0', '00:00'];
        yield 'spaces around h and minutes' => ['18 h 30', '18:30'];
        yield 'spaces around a colon' => ['18 : 30', '18:30'];
        yield 'no-break space before h' => ["8\u{00A0}h", '08:00'];
        yield 'no-break space after h' => ["8h\u{00A0}30", '08:30'];
        yield 'narrow no-break space before a colon' => ["8\u{202F}:30", '08:30'];
        yield 'leading no-break space' => ["\u{00A0}8h", '08:00'];
        yield 'trailing zero width no-break space' => ["0830\u{FEFF}", '08:30'];
    }

    #[DataProvider('readableTimeProvider')]
    public function testReverseTransformRewritesAReadableTimeAsHoursAndMinutes(string $typedTime, string $expectedTime): void
    {
        $this->assertSame($expectedTime, (new FrenchTimeTransformer())->reverseTransform($typedTime));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableTimeProvider(): iterable
    {
        yield 'hours past 23' => ['24:00'];
        yield 'minutes past 59' => ['8h60'];
        yield 'one digit of minutes' => ['8h3'];
        yield 'letters' => ['abc'];
        yield 'five digits' => ['12345'];
        yield 'a time with seconds' => ['08:00:00'];
        yield 'digits that are not latin digits' => ["\u{0668}h"];
        yield 'spaces around an unreadable time' => [' 24h '];
    }

    #[DataProvider('unreadableTimeProvider')]
    public function testReverseTransformLeavesAnUnreadableTimeAsTyped(string $typedTime): void
    {
        $this->assertSame($typedTime, (new FrenchTimeTransformer())->reverseTransform($typedTime));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function emptyTimeProvider(): iterable
    {
        yield 'an empty string' => [''];
        yield 'null' => [null];
    }

    #[DataProvider('emptyTimeProvider')]
    public function testReverseTransformGivesNullForAnEmptyTime(?string $emptyTime): void
    {
        $this->assertNull((new FrenchTimeTransformer())->reverseTransform($emptyTime));
    }

    public function testTransformShowsNoTimeAsAnEmptyString(): void
    {
        $this->assertSame('', (new FrenchTimeTransformer())->transform(null));
    }

    public function testTransformShowsAStoredTimeInFrench(): void
    {
        $this->assertSame('8h30', (new FrenchTimeTransformer())->transform('08:30'));
        $this->assertSame('8h', (new FrenchTimeTransformer())->transform('08:00'));
        $this->assertSame('0h', (new FrenchTimeTransformer())->transform('00:00'));
    }
}
