<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\FrenchHolidayCalculator;
use App\Service\GeolocationSourceStatusStore;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapDefinitionConverter;
use App\Service\MapScheduleStateCalculator;
use App\Service\MapScheduleStateDescriber;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Twig\Components\MapLive;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;

class MapLiveComponentTest extends TestCase
{
    public function testInfoWindowEscapesTheNameOfTheObject(): void
    {
        $mapConfigBuilder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource([
            [
                'mapName' => 'fleet',
                'objects' => [['name' => '<img src=x onerror=alert(1)>', 'enable_sandbox' => true]],
            ],
        ]));
        $geolocatedObjectsPool = new ArrayAdapter();
        $mapLive = new MapLive(
            $mapConfigBuilder,
            new MapScheduleStateCalculator($mapConfigBuilder, new MapDefinitionConverter(), new FrenchHolidayCalculator(), $geolocatedObjectsPool),
            new MapScheduleStateDescriber(),
            new NullLogger(),
            $geolocatedObjectsPool,
            new GeolocationSourceStatusStore($geolocatedObjectsPool, new NullLogger(), new Clock()),
        );
        $mapLive->mapName = 'fleet';

        $mapLive->getMap();
        $mapLive->refreshMap();
        $markers = $mapLive->getMap()->toArray()['markers'];

        $this->assertCount(1, $markers);
        $this->assertSame('<h4>&lt;img src=x onerror=alert(1)&gt;</h4>', $markers[0]['infoWindow']['content']);
    }
}
