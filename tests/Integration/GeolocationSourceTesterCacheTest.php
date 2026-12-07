<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\FrenchHolidayCalculator;
use App\Service\GeolocationSourceTester;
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

class GeolocationSourceTesterCacheTest extends KernelTestCase
{
    private const string MAP_NAME = 'tester_cache_map';

    private const string SOURCE_URL = 'https://a.test/position';

    private CacheItemPoolInterface $geolocatedObjectsPool;

    private MockHttpClient $countingHttpClient;

    private int $sourceCallsCount = 0;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->sourceCallsCount = 0;
        $this->countingHttpClient = new MockHttpClient(function (): MockResponse {
            ++$this->sourceCallsCount;

            return new MockResponse('{"lat": 48.1, "lng": 2.1}');
        });

        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $this->geolocatedObjectsPool = $geolocatedObjectsPool;
        $this->geolocatedObjectsPool->clear();
    }

    protected function tearDown(): void
    {
        $this->geolocatedObjectsPool->clear();

        parent::tearDown();
    }

    public function testATestWritesNothingInThePositionCacheSoThePublicPageStillCallsTheSource(): void
    {
        $geolocationSourceTester = new GeolocationSourceTester($this->countingHttpClient, new NullLogger());
        $testResult = $geolocationSourceTester->testSource(self::MAP_NAME, 'Cache Test Object', self::SOURCE_URL, [], 'lat', 'lng');
        $this->assertTrue($testResult->isSuccessful());
        $this->assertSame(1, $this->sourceCallsCount);

        $mapLive = $this->buildMapLive($this->countingHttpClient);
        $mapLive->getMap();

        $this->assertSame(2, $this->sourceCallsCount);
        $this->assertTrue($mapLive->hasMarkers);
    }

    public function testATestIgnoresAPositionAlreadyCachedByThePublicPage(): void
    {
        $this->buildMapLive($this->countingHttpClient)->getMap();
        $this->assertSame(1, $this->sourceCallsCount);

        $geolocationSourceTester = new GeolocationSourceTester($this->countingHttpClient, new NullLogger());
        $geolocationSourceTester->testSource(self::MAP_NAME, 'Cache Test Object', self::SOURCE_URL, [], 'lat', 'lng');

        $this->assertSame(2, $this->sourceCallsCount);
    }

    private function buildMapLive(MockHttpClient $httpClient): MapLive
    {
        $mapConfigBuilder = new MapConfigBuilder(
            new JsonMapConfigurationSource([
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
                            'url' => self::SOURCE_URL,
                            'latitude_json_path' => 'lat',
                            'longitude_json_path' => 'lng',
                        ],
                    ],
                ],
            ]),
            $httpClient,
            new FrenchHolidayCalculator(),
            new NullLogger(),
            new PivotMapConfigurationValidator(Validation::createValidator()),
        );

        $mapLive = new MapLive($mapConfigBuilder, new NullLogger(), $this->geolocatedObjectsPool);
        $mapLive->mapName = self::MAP_NAME;

        return $mapLive;
    }
}
