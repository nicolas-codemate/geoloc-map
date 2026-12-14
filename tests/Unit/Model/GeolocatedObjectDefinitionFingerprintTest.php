<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\GeolocatedObjectDefinitionFingerprint;
use PHPUnit\Framework\TestCase;

class GeolocatedObjectDefinitionFingerprintTest extends TestCase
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
            GeolocatedObjectDefinitionFingerprint::compute('fleet', self::DEFINITION_ARGUMENTS),
            GeolocatedObjectDefinitionFingerprint::compute('fleet', self::DEFINITION_ARGUMENTS),
        );
    }

    public function testAnAddedDefinitionFieldChangesTheFingerprint(): void
    {
        $this->assertNotSame(
            GeolocatedObjectDefinitionFingerprint::compute('fleet', self::DEFINITION_ARGUMENTS),
            GeolocatedObjectDefinitionFingerprint::compute('fleet', [...self::DEFINITION_ARGUMENTS, 'futureField' => 'x']),
        );
    }

    public function testAnotherMapNameChangesTheFingerprint(): void
    {
        $this->assertNotSame(
            GeolocatedObjectDefinitionFingerprint::compute('fleet', self::DEFINITION_ARGUMENTS),
            GeolocatedObjectDefinitionFingerprint::compute('other_fleet', self::DEFINITION_ARGUMENTS),
        );
    }
}
