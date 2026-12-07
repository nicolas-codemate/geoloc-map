<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Twig\Components\MapLive;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class MapLivePoolInjectionTest extends KernelTestCase
{
    public function testMapLiveReadsTheGeolocatedObjectsPool(): void
    {
        self::bootKernel();
        $mapLive = static::getContainer()->get(MapLive::class);

        $injectedPool = new \ReflectionProperty(MapLive::class, 'geolocatedObjectsCache')->getValue($mapLive);

        $this->assertSame(static::getContainer()->get('geolocated_objects'), $injectedPool);
    }
}
