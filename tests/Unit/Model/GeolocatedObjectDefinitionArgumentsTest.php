<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\GeolocatedObjectDefinitionArguments;
use PHPUnit\Framework\TestCase;

class GeolocatedObjectDefinitionArgumentsTest extends TestCase
{
    public function testAPivotObjectGivesTheArrayHashedByTheFingerprintWithItsKeysInOrder(): void
    {
        $definitionArguments = GeolocatedObjectDefinitionArguments::fromNormalizedPivotObject([
            'enable_sandbox' => false,
            'longitude_json_path' => 'position.lng',
            'latitude_json_path' => 'position.lat',
            'query_params' => ['vehicle' => '42'],
            'url' => 'https://example.test/position',
            'name' => 'Truck',
        ]);

        $this->assertSame(
            [
                'name' => 'Truck',
                'url' => 'https://example.test/position',
                'method' => 'GET',
                'queryParams' => ['vehicle' => '42'],
                'latitudeJsonPath' => 'position.lat',
                'longitudeJsonPath' => 'position.lng',
                'sandbox' => false,
            ],
            $definitionArguments->toArray(),
        );
    }

    public function testASandboxPivotObjectWithoutSourceGivesEmptySourceValues(): void
    {
        $definitionArguments = GeolocatedObjectDefinitionArguments::fromNormalizedPivotObject([
            'name' => 'Demo van',
            'enable_sandbox' => true,
        ]);

        $this->assertSame(
            [
                'name' => 'Demo van',
                'url' => '',
                'method' => 'GET',
                'queryParams' => [],
                'latitudeJsonPath' => '',
                'longitudeJsonPath' => '',
                'sandbox' => true,
            ],
            $definitionArguments->toArray(),
        );
    }

    public function testASourceTestOfANewObjectGivesAnEmptyNameAndNoSandbox(): void
    {
        $definitionArguments = GeolocatedObjectDefinitionArguments::forSourceTest(
            null,
            'https://example.test/position',
            ['token' => 'secret'],
            'lat',
            'lng',
        );

        $this->assertSame(
            [
                'name' => '',
                'url' => 'https://example.test/position',
                'method' => 'GET',
                'queryParams' => ['token' => 'secret'],
                'latitudeJsonPath' => 'lat',
                'longitudeJsonPath' => 'lng',
                'sandbox' => false,
            ],
            $definitionArguments->toArray(),
        );
    }
}
