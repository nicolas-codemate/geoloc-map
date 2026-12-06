<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\FrenchHolidayCalculator;
use App\Service\MapConfigBuilder;
use App\Twig\Components\MapLive;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveCacheTest extends KernelTestCase
{
    private const MAP_NAME = 'cache_test_map';

    private CacheItemPoolInterface $geolocatedObjectsPool;
    private int $sourceCallsCount = 0;
    private MapLive $mapLive;

    protected function setUp(): void
    {
        self::bootKernel();

        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $this->geolocatedObjectsPool = $geolocatedObjectsPool;
        $this->geolocatedObjectsPool->clear();

        $this->sourceCallsCount = 0;
        $countingHttpClient = new MockHttpClient(function (): MockResponse {
            ++$this->sourceCallsCount;

            return new MockResponse(json_encode(['lat' => 48.8575, 'lng' => 2.3514], JSON_THROW_ON_ERROR));
        });

        $mapConfigBuilder = new MapConfigBuilder(
            [
                [
                    'mapName' => self::MAP_NAME,
                    'default_latitude' => 48.8575,
                    'default_longitude' => 2.3514,
                    'default_zoom_level' => 12,
                    'refresh_interval' => 5000,
                    'time_ranges' => [],
                    'objects' => [
                        [
                            'name' => 'Cache Test Object',
                            'url' => 'https://example.test/position',
                            'latitude_json_path' => 'lat',
                            'longitude_json_path' => 'lng',
                        ],
                    ],
                ],
            ],
            $countingHttpClient,
            new FrenchHolidayCalculator(),
            new NullLogger(),
        );

        $this->mapLive = new MapLive($mapConfigBuilder, new NullLogger(), $this->geolocatedObjectsPool);
        $this->mapLive->mapName = self::MAP_NAME;
    }

    protected function tearDown(): void
    {
        $this->geolocatedObjectsPool->clear();

        parent::tearDown();
    }

    public function testTwoRefreshesWithinTheRefreshIntervalCallTheSourceOnce(): void
    {
        $this->mapLive->getMap();
        $this->mapLive->refreshMap();
        $this->mapLive->refreshMap();

        $this->assertSame(1, $this->sourceCallsCount);
        $this->assertTrue($this->mapLive->hasMarkers);
    }

    public function testRefreshAfterTheCachedEntryIsGoneCallsTheSourceAgain(): void
    {
        $this->mapLive->getMap();
        $this->geolocatedObjectsPool->clear();
        $this->mapLive->refreshMap();

        $this->assertSame(2, $this->sourceCallsCount);
        $this->assertTrue($this->mapLive->hasMarkers);
    }
}
