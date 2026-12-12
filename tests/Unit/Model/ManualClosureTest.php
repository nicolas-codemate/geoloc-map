<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\ManualClosure;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class ManualClosureTest extends TestCase
{
    public function testClosureWithAnEndIsActiveBeforeItAndInactiveAtAndAfterIt(): void
    {
        $manualClosure = new ManualClosure(new DateTimeImmutable('2026-12-12 10:00:00'), new DateTimeImmutable('2026-12-15 08:00:00'));

        $this->assertTrue($manualClosure->isActiveAt(new DateTimeImmutable('2026-12-15 07:59:59')));
        $this->assertFalse($manualClosure->isActiveAt(new DateTimeImmutable('2026-12-15 08:00:00')));
        $this->assertFalse($manualClosure->isActiveAt(new DateTimeImmutable('2026-12-15 08:00:01')));
    }

    public function testClosureWithoutAnEndStaysActive(): void
    {
        $manualClosure = new ManualClosure(new DateTimeImmutable('2026-12-12 10:00:00'), null);

        $this->assertTrue($manualClosure->isActiveAt(new DateTimeImmutable('2030-01-01 00:00:00')));
    }
}
