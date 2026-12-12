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

class MapLiveFirstRenderTest extends KernelTestCase
{
    use MapLiveBuildingTrait;

    private const string MAP_NAME = 'first_render_map';

    private int $sourceCallsCount = 0;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->useClearedGeolocatedObjectsPool();

        $this->sourceCallsCount = 0;
    }

    public function testFirstRenderCallsNoSourceAndTheFirstRefreshPlacesTheMarker(): void
    {
        $mapLive = $this->buildMapLiveOnMap([$this->buildObjectConfiguration()]);

        $this->assertSame([], $this->getMarkerIds($mapLive));
        $this->assertSame(0, $this->sourceCallsCount);
        $this->assertTrue($mapLive->isLoading);
        $this->assertTrue($mapLive->hasMarkers);

        $mapLive->refreshMap();

        $this->assertSame(1, $this->sourceCallsCount);
        $markers = $mapLive->getMap()->toArray()['markers'];
        $this->assertCount(1, $markers);
        $this->assertEqualsWithDelta(self::FIRST_SOURCE_LATITUDE, $markers[0]['position']['lat'], self::LATITUDE_TOLERANCE);
        $this->assertFalse($mapLive->isLoading);
        $this->assertTrue($mapLive->hasMarkers);
    }

    public function testRefreshOfAMapWithoutPositionEndsTheLoading(): void
    {
        $failingSource = new MockHttpClient(new MockResponse('', ['http_code' => 503]));
        $mapLive = $this->buildMapLiveOnMap([$this->buildObjectConfiguration()], $failingSource);

        $mapLive->getMap();
        $mapLive->refreshMap();

        $this->assertFalse($mapLive->isLoading);
        $this->assertFalse($mapLive->hasMarkers);
    }

    public function testFirstRenderOfAMapWithoutObjectShowsItsMessageAtOnce(): void
    {
        $mapLive = $this->buildMapLiveOnMap([]);

        $mapLive->getMap();

        $this->assertFalse($mapLive->isLoading);
        $this->assertFalse($mapLive->hasMarkers);
        $this->assertSame(0, $this->sourceCallsCount);
    }

    public function testFirstRenderOfAMapClosedByItsTimeRulesShowsItsMessageAtOnce(): void
    {
        $mapLive = $this->buildMapLiveOnMap([$this->buildObjectConfiguration()], timeRanges: [['days' => ['Monday'], 'startTime' => 'closed']]);

        $mapLive->getMap();

        $this->assertFalse($mapLive->isLoading);
        $this->assertFalse($mapLive->hasMarkers);
        $this->assertSame(0, $this->sourceCallsCount);
    }

    /**
     * @param list<array<string, mixed>> $objectConfigurations
     * @param list<array<string, mixed>> $timeRanges
     */
    private function buildMapLiveOnMap(array $objectConfigurations, ?MockHttpClient $sourceHttpClient = null, array $timeRanges = []): MapLive
    {
        $sourceHttpClient ??= new MockHttpClient(function (string $method, string $url): MockResponse {
            ++$this->sourceCallsCount;

            return $this->answerWithThePositionOfTheRequestedSource($url);
        });

        $mapConfigurationSource = new JsonMapConfigurationSource([
            [
                'mapName' => self::MAP_NAME,
                'default_latitude' => 48.8575,
                'default_longitude' => 2.3514,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'time_ranges' => $timeRanges,
                'objects' => $objectConfigurations,
            ],
        ]);

        return $this->buildMapLive($mapConfigurationSource, $sourceHttpClient, new NullLogger(), self::MAP_NAME);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildObjectConfiguration(): array
    {
        return [
            'name' => 'Delivery van',
            'url' => self::FIRST_SOURCE_URL,
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ];
    }
}
