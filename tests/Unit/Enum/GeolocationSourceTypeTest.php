<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\GeolocationSourceType;
use PHPUnit\Framework\TestCase;

class GeolocationSourceTypeTest extends TestCase
{
    public function testCasesUseTheirFormValues(): void
    {
        $this->assertSame(
            ['http', 'sandbox'],
            array_map(static fn (GeolocationSourceType $sourceType): string => $sourceType->value, GeolocationSourceType::cases()),
        );
    }

    public function testEveryCaseHasADistinctFrenchLabel(): void
    {
        $labels = array_map(static fn (GeolocationSourceType $sourceType): string => $sourceType->getFrenchLabel(), GeolocationSourceType::cases());

        $this->assertSame(['Source HTTP', 'Simulation'], $labels);
    }

    public function testOnlyTheSimulationEnablesTheSandbox(): void
    {
        $this->assertFalse(GeolocationSourceType::Http->isSandboxEnabled());
        $this->assertTrue(GeolocationSourceType::Sandbox->isSandboxEnabled());
    }

    public function testSourceTypeIsReadBackFromTheStoredSandboxFlag(): void
    {
        $this->assertSame(GeolocationSourceType::Sandbox, GeolocationSourceType::fromSandboxEnabled(true));
        $this->assertSame(GeolocationSourceType::Http, GeolocationSourceType::fromSandboxEnabled(false));
    }
}
