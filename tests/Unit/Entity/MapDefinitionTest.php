<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\MapDefinition;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;

class MapDefinitionTest extends TestCase
{
    public function testAMapThatIsNotStoredYetHasNoStoredId(): void
    {
        $mapDefinition = new MapDefinition('fleet', 48.8575, 2.3514, 12, 5000, 600, null, new DateTimeImmutable('2026-12-14 10:00:00'));

        $this->expectException(LogicException::class);

        $mapDefinition->getStoredId();
    }
}
