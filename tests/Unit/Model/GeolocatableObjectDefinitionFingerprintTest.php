<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\GeolocatableObjectDefinitionFingerprint;
use PHPUnit\Framework\TestCase;

class GeolocatableObjectDefinitionFingerprintTest extends TestCase
{
    private const DEFINITION_ARGUMENTS = [
        'name' => 'Truck',
        'url' => 'https://example.test/position',
        'method' => 'GET',
        'queryParams' => [],
        'latitudeJsonPath' => 'lat',
        'longitudeJsonPath' => 'lng',
        'sandbox' => false,
    ];

    public function testSameArgumentsGiveTheSameFingerprint(): void
    {
        $this->assertSame(
            GeolocatableObjectDefinitionFingerprint::compute('fleet', self::DEFINITION_ARGUMENTS),
            GeolocatableObjectDefinitionFingerprint::compute('fleet', self::DEFINITION_ARGUMENTS),
        );
    }

    public function testAnAddedDefinitionFieldChangesTheFingerprint(): void
    {
        $this->assertNotSame(
            GeolocatableObjectDefinitionFingerprint::compute('fleet', self::DEFINITION_ARGUMENTS),
            GeolocatableObjectDefinitionFingerprint::compute('fleet', [...self::DEFINITION_ARGUMENTS, 'futureField' => 'x']),
        );
    }

    public function testAnotherMapNameChangesTheFingerprint(): void
    {
        $this->assertNotSame(
            GeolocatableObjectDefinitionFingerprint::compute('fleet', self::DEFINITION_ARGUMENTS),
            GeolocatableObjectDefinitionFingerprint::compute('other_fleet', self::DEFINITION_ARGUMENTS),
        );
    }
}
