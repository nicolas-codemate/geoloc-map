<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Twig\Components\MapLive;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveCacheTest extends KernelTestCase
{
    use MapLiveBuildingTrait;

    private const MAP_NAME = 'cache_test_map';
    private const float LARGEST_SANDBOX_MOVE_IN_DEGREES = 0.002;

    private int $sourceCallsCount = 0;
    private MapLive $mapLive;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->useClearedGeolocatedObjectsPool();

        $this->sourceCallsCount = 0;
        $this->mapLive = $this->buildMapLiveOnSource(self::MAP_NAME, self::FIRST_SOURCE_URL);
    }

    public function testTwoRefreshesWithinTheRefreshIntervalCallTheSourceOnce(): void
    {
        $this->openMapPage($this->mapLive);
        $this->mapLive->refreshMap();

        $this->assertSame(1, $this->sourceCallsCount);
        $this->assertTrue($this->mapLive->hasMarkers);
    }

    public function testRefreshAfterTheCachedEntryIsGoneCallsTheSourceAgain(): void
    {
        $this->openMapPage($this->mapLive);
        $this->geolocatedObjectsPool->clear();
        $this->mapLive->refreshMap();

        $this->assertSame(2, $this->sourceCallsCount);
        $this->assertTrue($this->mapLive->hasMarkers);
    }

    public function testTwoMapsWithAnObjectOfTheSameNameDoNotShareTheirCachedPosition(): void
    {
        $firstMapLive = $this->buildMapLiveOnSource('first_map', self::FIRST_SOURCE_URL);
        $secondMapLive = $this->buildMapLiveOnSource('second_map', self::SECOND_SOURCE_URL);

        $firstMapPosition = $this->getFirstMarkerPosition($firstMapLive);
        $secondMapPosition = $this->getFirstMarkerPosition($secondMapLive);

        $this->assertSame(2, $this->sourceCallsCount);
        $this->assertEqualsWithDelta(self::FIRST_SOURCE_LATITUDE, $firstMapPosition['lat'], self::LATITUDE_TOLERANCE);
        $this->assertEqualsWithDelta(self::SECOND_SOURCE_LATITUDE, $secondMapPosition['lat'], self::LATITUDE_TOLERANCE);
    }

    public function testChangingTheSourceUrlOfAnObjectCallsTheSourceAgain(): void
    {
        $this->getFirstMarkerPosition($this->mapLive);
        $positionAfterUrlChange = $this->getFirstMarkerPosition($this->buildMapLiveOnSource(self::MAP_NAME, self::SECOND_SOURCE_URL));

        $this->assertSame(2, $this->sourceCallsCount);
        $this->assertEqualsWithDelta(self::SECOND_SOURCE_LATITUDE, $positionAfterUrlChange['lat'], self::LATITUDE_TOLERANCE);
    }

    public function testDisablingTheSandboxOfAnObjectCallsTheSourceInsteadOfReturningTheMockedPosition(): void
    {
        $sandboxedMapLive = $this->buildMapLiveOnSource(self::MAP_NAME, self::FIRST_SOURCE_URL, isSandboxed: true);
        $this->getFirstMarkerPosition($sandboxedMapLive);
        $this->assertSame(0, $this->sourceCallsCount);

        $realPosition = $this->getFirstMarkerPosition($this->mapLive);

        $this->assertSame(1, $this->sourceCallsCount);
        $this->assertEqualsWithDelta(self::FIRST_SOURCE_LATITUDE, $realPosition['lat'], self::LATITUDE_TOLERANCE);
    }

    public function testASandboxedObjectMovesFromItsCachedPositionNotFromTheDefaultCoordinates(): void
    {
        $firstPosition = $this->getFirstMarkerPosition($this->buildMapLiveOnSource(self::MAP_NAME, self::FIRST_SOURCE_URL, isSandboxed: true));
        $nextPosition = $this->getFirstMarkerPosition($this->buildMapLiveOnSource(self::MAP_NAME, self::FIRST_SOURCE_URL, isSandboxed: true, defaultLatitude: 10.0));

        $this->assertEqualsWithDelta($firstPosition['lat'], $nextPosition['lat'], self::LARGEST_SANDBOX_MOVE_IN_DEGREES);
    }

    private function buildMapLiveOnSource(string $mapName, string $sourceUrl, bool $isSandboxed = false, float $defaultLatitude = 48.8575): MapLive
    {
        $countingHttpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            ++$this->sourceCallsCount;

            return $this->answerWithThePositionOfTheRequestedSource($url);
        });

        $mapConfigurationSource = new JsonMapConfigurationSource([
            [
                'mapName' => $mapName,
                'default_latitude' => $defaultLatitude,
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
        ]);

        return $this->buildMapLive($mapConfigurationSource, $countingHttpClient, new NullLogger(), $mapName);
    }

    /**
     * @return array{lat: float, lng: float}
     */
    private function getFirstMarkerPosition(MapLive $mapLive): array
    {
        $this->openMapPage($mapLive);
        $markers = $mapLive->getMap()->toArray()['markers'];
        $this->assertNotEmpty($markers);

        return $markers[0]['position'];
    }
}
