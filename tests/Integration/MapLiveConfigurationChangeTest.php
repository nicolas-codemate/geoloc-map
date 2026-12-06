<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\MapConfig;
use App\Service\FrenchHolidayCalculator;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Twig\Components\MapLive;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveConfigurationChangeTest extends KernelTestCase
{
    private const MAP_NAME = 'configuration_change_map';
    private const INITIAL_CUSTOM_MESSAGE = 'Initial message';
    private const UPDATED_CUSTOM_MESSAGE = 'Updated message';
    private const FIRST_OBJECT_NAME = 'First Object';
    private const SECOND_OBJECT_NAME = 'Second Object';
    private const FIRST_SOURCE_URL = 'https://a.test/position';
    private const FIRST_SOURCE_LATITUDE = 48.1;
    private const SECOND_SOURCE_URL = 'https://b.test/position';
    private const SECOND_SOURCE_LATITUDE = 45.7;
    private const LATITUDE_TOLERANCE = 0.0001;

    private CacheItemPoolInterface $geolocatedObjectsPool;
    private MutableMapConfigurationSource $mutableSource;
    private BufferingLogger $logger;
    private MapLive $mapLive;

    /**
     * @var list<string>
     */
    private array $requestedUrls = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $this->geolocatedObjectsPool = $geolocatedObjectsPool;
        $this->geolocatedObjectsPool->clear();

        $this->requestedUrls = [];
        $this->logger = new BufferingLogger();
        $this->mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
    }

    protected function tearDown(): void
    {
        $this->geolocatedObjectsPool->clear();

        parent::tearDown();
    }

    public function testRefreshAfterCustomMessageChangeReturnsTheNewMessage(): void
    {
        $this->openPageOn([$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)], self::INITIAL_CUSTOM_MESSAGE);
        $this->assertSame(self::INITIAL_CUSTOM_MESSAGE, $this->mapLive->customMessage);

        $this->mutableSource->replaceMapConfigurations([
            $this->buildMapConfiguration(self::UPDATED_CUSTOM_MESSAGE, [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)]),
        ]);
        $this->mapLive->refreshMap();

        $this->assertSame(self::UPDATED_CUSTOM_MESSAGE, $this->mapLive->customMessage);
    }

    public function testRefreshAfterObjectRemovalNoLongerShowsItsMarker(): void
    {
        $this->openPageOn([
            $this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL),
            $this->buildObjectConfiguration(self::SECOND_OBJECT_NAME, self::FIRST_SOURCE_URL),
        ]);
        $this->assertSame([self::FIRST_OBJECT_NAME, self::SECOND_OBJECT_NAME], $this->getMarkerIds());

        $this->mutableSource->replaceMapConfigurations([
            $this->buildMapConfiguration(self::INITIAL_CUSTOM_MESSAGE, [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)]),
        ]);
        $this->mapLive->refreshMap();

        $this->assertSame([self::FIRST_OBJECT_NAME], $this->getMarkerIds());
        $this->assertTrue($this->mapLive->hasMarkers);
    }

    public function testRefreshOnDeletedMapDoesNotThrowAndShowsNoData(): void
    {
        $this->openPageOn([$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)], self::INITIAL_CUSTOM_MESSAGE);
        $this->assertNotEmpty($this->getMarkerIds());

        $this->mutableSource->replaceMapConfigurations([]);
        $this->mapLive->refreshMap();

        $this->assertFalse($this->mapLive->hasMarkers);
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $this->mapLive->customMessage);
        $this->assertSame([], $this->getMarkerIds());
        $this->assertCount(1, $this->findInfoLogsNamingTheMap());
    }

    public function testRefreshAfterObjectUrlChangeQueriesTheNewUrl(): void
    {
        $this->openPageOn([$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)]);
        $this->assertSame([self::FIRST_SOURCE_URL], $this->requestedUrls);

        $this->mutableSource->replaceMapConfigurations([
            $this->buildMapConfiguration(self::INITIAL_CUSTOM_MESSAGE, [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::SECOND_SOURCE_URL)]),
        ]);
        $this->mapLive->refreshMap();

        $this->assertSame(self::SECOND_SOURCE_URL, end($this->requestedUrls));
        $markers = $this->mapLive->getMap()->toArray()['markers'];
        $this->assertCount(1, $markers);
        $this->assertEqualsWithDelta(self::SECOND_SOURCE_LATITUDE, $markers[0]['position']['lat'], self::LATITUDE_TOLERANCE);
    }

    /**
     * @param list<array<string, mixed>> $objectConfigurations
     */
    private function openPageOn(array $objectConfigurations, string $customMessage = self::INITIAL_CUSTOM_MESSAGE): void
    {
        $this->mutableSource->replaceMapConfigurations([
            $this->buildMapConfiguration($customMessage, $objectConfigurations),
        ]);

        $recordingHttpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requestedUrls[] = $url;

            $position = self::SECOND_SOURCE_URL === $url
                ? ['lat' => self::SECOND_SOURCE_LATITUDE, 'lng' => 4.8]
                : ['lat' => self::FIRST_SOURCE_LATITUDE, 'lng' => 2.1];

            return new MockResponse(json_encode($position, JSON_THROW_ON_ERROR));
        });

        $mapConfigBuilder = new MapConfigBuilder(
            $this->mutableSource,
            $recordingHttpClient,
            new FrenchHolidayCalculator(),
            $this->logger,
        );

        $this->mapLive = new MapLive($mapConfigBuilder, $this->logger, $this->geolocatedObjectsPool);
        $this->mapLive->mapName = self::MAP_NAME;
        $this->mapLive->getMap();
    }

    /**
     * @param list<array<string, mixed>> $objectConfigurations
     *
     * @return array<string, mixed>
     */
    private function buildMapConfiguration(string $customMessage, array $objectConfigurations): array
    {
        return [
            'mapName' => self::MAP_NAME,
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'custom_message' => $customMessage,
            'time_ranges' => [],
            'objects' => $objectConfigurations,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildObjectConfiguration(string $name, string $url): array
    {
        return [
            'name' => $name,
            'url' => $url,
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ];
    }

    /**
     * @return list<string>
     */
    private function getMarkerIds(): array
    {
        return array_column($this->mapLive->getMap()->toArray()['markers'], 'id');
    }

    /**
     * @return list<string>
     */
    private function findInfoLogsNamingTheMap(): array
    {
        return array_values(array_filter(
            $this->logger->cleanLogs(),
            fn(array $log): bool => 'info' === $log[0] && str_contains($log[1], self::MAP_NAME),
        ));
    }
}
