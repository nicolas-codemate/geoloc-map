<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\Weekday;
use PHPUnit\Framework\TestCase;

class WeekdayTest extends TestCase
{
    public function testCasesStartOnMondayAndUsePivotValues(): void
    {
        $this->assertSame(
            ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
            array_map(static fn (Weekday $weekday): string => $weekday->value, Weekday::cases()),
        );
    }

    public function testEveryCaseHasADistinctFrenchLabel(): void
    {
        $labels = array_map(static fn (Weekday $weekday): string => $weekday->getFrenchLabel(), Weekday::cases());

        $this->assertSame(['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'], $labels);
    }
}
