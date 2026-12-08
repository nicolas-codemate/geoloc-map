<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\Coordinates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CoordinatesTest extends TestCase
{
    /**
     * @return iterable<string, array{float, string}>
     */
    public static function defaultCoordinateProvider(): iterable
    {
        yield 'more than 7 decimals' => [48.85751234567891, '48.8575123'];
        yield 'already rounded' => [2.9876543, '2.9876543'];
        yield 'negative zero' => [-0.0, '0.0'];
        yield 'negative value that rounds to zero' => [-0.00000001, '0.0'];
        yield 'positive zero' => [0.0, '0.0'];
    }

    #[DataProvider('defaultCoordinateProvider')]
    public function testRoundsDefaultCoordinatesToSevenDecimalsAndNeverKeepsANegativeZero(float $coordinate, string $expectedEncodedValue): void
    {
        $roundedCoordinate = Coordinates::roundDefaultCoordinate($coordinate);

        $this->assertSame($expectedEncodedValue, json_encode($roundedCoordinate, JSON_PRESERVE_ZERO_FRACTION));
    }
}
