<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use App\Twig\FrenchHourFilter;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class FrenchHourFilterTest extends TestCase
{
    public function testItFormatsAnInstantInFrench(): void
    {
        $this->assertSame('17h', (new FrenchHourFilter())->formatInFrench(new DateTimeImmutable('2025-06-13 17:00:30')));
    }
}
