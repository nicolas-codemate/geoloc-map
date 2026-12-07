<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\FrenchHolidayCalculator;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Service\PivotMapConfigurationValidator;
use App\Twig\Components\MapLive;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Validation;

class MapLiveCacheTest extends KernelTestCase
{
    private const MAP_NAME = 'cache_test_map';
    private const FIRST_SOURCE_URL = 'https://a.test/position';
    private const FIRST_SOURCE_LATITUDE = 48.1;
    private const SECOND_SOURCE_URL = 'https://b.test/position';
    private const SECOND_SOURCE_LATITUDE = 45.7;
    private const LATITUDE_TOLERANCE = 0.0001;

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
        $this->mapLive = $this->buildMapLive(self::MAP_NAME, self::FIRST_SOURCE_URL);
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

    public function testTwoMapsWithAnObjectOfTheSameNameDoNotShareTheirCachedPosition(): void
    {
        $firstMapLive = $this->buildMapLive('first_map', self::FIRST_SOURCE_URL);
        $secondMapLive = $this->buildMapLive('second_map', self::SECOND_SOURCE_URL);

        $firstMapPosition = $this->getFirstMarkerPosition($firstMapLive);
        $secondMapPosition = $this->getFirstMarkerPosition($secondMapLive);

        $this->assertSame(2, $this->sourceCallsCount);
        $this->assertEqualsWithDelta(self::FIRST_SOURCE_LATITUDE, $firstMapPosition['lat'], self::LATITUDE_TOLERANCE);
        $this->assertEqualsWithDelta(self::SECOND_SOURCE_LATITUDE, $secondMapPosition['lat'], self::LATITUDE_TOLERANCE);
    }

    public function testChangingTheSourceUrlOfAnObjectCallsTheSourceAgain(): void
    {
        $this->getFirstMarkerPosition($this->mapLive);
        $positionAfterUrlChange = $this->getFirstMarkerPosition($this->buildMapLive(self::MAP_NAME, self::SECOND_SOURCE_URL));

        $this->assertSame(2, $this->sourceCallsCount);
        $this->assertEqualsWithDelta(self::SECOND_SOURCE_LATITUDE, $positionAfterUrlChange['lat'], self::LATITUDE_TOLERANCE);
    }

    public function testDisablingTheSandboxOfAnObjectCallsTheSourceInsteadOfReturningTheMockedPosition(): void
    {
        $sandboxedMapLive = $this->buildMapLive(self::MAP_NAME, self::FIRST_SOURCE_URL, isSandboxed: true);
        $this->getFirstMarkerPosition($sandboxedMapLive);
        $this->assertSame(0, $this->sourceCallsCount);

        $realPosition = $this->getFirstMarkerPosition($this->mapLive);

        $this->assertSame(1, $this->sourceCallsCount);
        $this->assertEqualsWithDelta(self::FIRST_SOURCE_LATITUDE, $realPosition['lat'], self::LATITUDE_TOLERANCE);
    }

    private function buildMapLive(string $mapName, string $sourceUrl, bool $isSandboxed = false): MapLive
    {
        $countingHttpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            ++$this->sourceCallsCount;

            $position = self::SECOND_SOURCE_URL === $url
                ? ['lat' => self::SECOND_SOURCE_LATITUDE, 'lng' => 4.8]
                : ['lat' => self::FIRST_SOURCE_LATITUDE, 'lng' => 2.1];

            return new MockResponse(json_encode($position, JSON_THROW_ON_ERROR));
        });

        $mapConfigBuilder = new MapConfigBuilder(
            new JsonMapConfigurationSource([
                [
                    'mapName' => $mapName,
                    'default_latitude' => 48.8575,
                    'default_longitude' => 2.3514,
                    'default_zoom_level' => 12,
                    'refresh_interval' => 5000,
                    'time_ranges' => [],
                    'objects' => [
                        [
                            'name' => 'Cache Test Object',
                            'url' => $sourceUrl,
                            'latitude_json_path' => 'lat',
                            'longitude_json_path' => 'lng',
                            'enable_sandbox' => $isSandboxed,
                        ],
                    ],
                ],
            ]),
            $countingHttpClient,
            new FrenchHolidayCalculator(),
            new NullLogger(),
            new PivotMapConfigurationValidator(Validation::createValidator()),
        );

        $mapLive = new MapLive($mapConfigBuilder, new NullLogger(), $this->geolocatedObjectsPool);
        $mapLive->mapName = $mapName;

        return $mapLive;
    }

    /**
     * @return array{lat: float, lng: float}
     */
    private function getFirstMarkerPosition(MapLive $mapLive): array
    {
        $markers = $mapLive->getMap()->toArray()['markers'];
        $this->assertNotEmpty($markers);

        return $markers[0]['position'];
    }
}
