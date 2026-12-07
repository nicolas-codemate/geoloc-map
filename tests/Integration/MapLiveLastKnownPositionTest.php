<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\FrenchHolidayCalculator;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Twig\Components\MapLive;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveLastKnownPositionTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const MAP_NAME = 'last_known_position_map';
    private const OBJECT_NAME = 'Tracked vehicle';
    private const WORKING_SOURCE_URL = 'https://working.test/position';
    private const FAILING_SOURCE_URL = 'https://failing.test/position';
    private const REFRESH_INTERVAL_IN_MILLISECONDS = 5000;
    private const DEFAULT_MAX_AGE_IN_SECONDS = 600;

    private CacheItemPoolInterface $geolocatedObjectsPool;
    private MutableMapConfigurationSource $mutableSource;
    private ClockInterface $clock;
    private bool $sourceIsFailing = false;
    private int $sourceCallsCount = 0;

    protected function setUp(): void
    {
        self::bootKernel();

        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $this->geolocatedObjectsPool = $geolocatedObjectsPool;
        $this->geolocatedObjectsPool->clear();

        $this->clock = static::mockTime(new \DateTimeImmutable('2026-03-10 10:00:00'));
        $this->sourceIsFailing = false;
        $this->sourceCallsCount = 0;
        $this->mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
    }

    protected function tearDown(): void
    {
        $this->geolocatedObjectsPool->clear();

        parent::tearDown();
    }

    public function testMarkerIsKeptDuringTheMaxAgeThenRemoved(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration(maxAgeInSeconds: self::DEFAULT_MAX_AGE_IN_SECONDS));
        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($mapLive));

        $this->sourceIsFailing = true;

        $this->clock->sleep(6);
        $mapLive->refreshMap();
        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($mapLive));
        $this->assertTrue($mapLive->hasMarkers);

        $this->clock->sleep(593);
        $mapLive->refreshMap();
        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($mapLive));

        $this->clock->sleep(2);
        $mapLive->refreshMap();
        $this->assertSame([], $this->getMarkerIds($mapLive));
        $this->assertFalse($mapLive->hasMarkers);
    }

    public function testPageOpenedDuringTheOutageShowsTheLastKnownPosition(): void
    {
        $configuration = $this->buildMapConfiguration(maxAgeInSeconds: self::DEFAULT_MAX_AGE_IN_SECONDS);
        $this->openPage($configuration);

        $this->sourceIsFailing = true;
        $this->clock->sleep(6);
        $newlyOpenedMapLive = $this->openPage($configuration);

        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($newlyOpenedMapLive));
        $this->assertTrue($newlyOpenedMapLive->hasMarkers);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function maxAgeProvider(): iterable
    {
        yield 'default of ten minutes' => [600];
        yield 'maximum of seven days' => [604_800];
    }

    #[DataProvider('maxAgeProvider')]
    public function testChangingTheUrlToAFailingSourceRemovesTheMarkerAtTheNextRefresh(int $maxAgeInSeconds): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration(maxAgeInSeconds: $maxAgeInSeconds));
        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($mapLive));

        $this->mutableSource->replaceMapConfigurations([
            $this->buildMapConfiguration(maxAgeInSeconds: $maxAgeInSeconds, sourceUrl: self::FAILING_SOURCE_URL),
        ]);
        $this->clock->sleep(6);
        $mapLive->refreshMap();

        $this->assertSame([], $this->getMarkerIds($mapLive));
        $this->assertFalse($mapLive->hasMarkers);
    }

    public function testSingleObjectWithoutPositionLeavesNoMarkerAndNoMarkersFlag(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration(sourceUrl: self::FAILING_SOURCE_URL, maxAgeInSeconds: self::DEFAULT_MAX_AGE_IN_SECONDS));
        $this->sourceIsFailing = true;

        $mapLive->refreshMap();

        $this->assertFalse($mapLive->hasMarkers);
        $this->assertSame([], $this->getMarkerIds($mapLive));
    }

    public function testMaxAgeOfZeroRemovesTheMarkerAtTheFirstFailureAfterTheInterval(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration(maxAgeInSeconds: 0));
        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($mapLive));

        $this->sourceIsFailing = true;
        $this->clock->sleep(6);
        $mapLive->refreshMap();

        $this->assertSame([], $this->getMarkerIds($mapLive));
        $this->assertFalse($mapLive->hasMarkers);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function maxAgeAtTheTimeOfTheSuccessProvider(): iterable
    {
        yield 'shorter max age' => [60];
        yield 'no conservation' => [0];
    }

    #[DataProvider('maxAgeAtTheTimeOfTheSuccessProvider')]
    public function testRaisingTheMaxAgeKeepsAPositionYoungerThanTheNewMaxAge(int $maxAgeAtTheTimeOfTheSuccessInSeconds): void
    {
        // The container pool expires entries on real time: this pool follows the mocked clock, as the real one follows real time.
        $this->geolocatedObjectsPool = new ArrayAdapter(clock: $this->clock);
        $mapLive = $this->openPage($this->buildMapConfiguration(maxAgeInSeconds: $maxAgeAtTheTimeOfTheSuccessInSeconds));
        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($mapLive));

        $this->mutableSource->replaceMapConfigurations([
            $this->buildMapConfiguration(maxAgeInSeconds: 600),
        ]);
        $this->sourceIsFailing = true;
        $this->clock->sleep(120);
        $mapLive->refreshMap();

        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($mapLive));
        $this->assertTrue($mapLive->hasMarkers);
    }

    public function testMissingMaxAgeBehavesAsTheDefaultOfTenMinutes(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration(maxAgeInSeconds: null));
        $this->sourceIsFailing = true;

        $this->clock->sleep(599);
        $mapLive->refreshMap();
        $this->assertSame([self::OBJECT_NAME], $this->getMarkerIds($mapLive));

        $this->clock->sleep(2);
        $mapLive->refreshMap();
        $this->assertSame([], $this->getMarkerIds($mapLive));
    }

    public function testRefreshIntervalOfAFractionOfASecondIsRoundedUpToWholeSeconds(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration(refreshIntervalInMilliseconds: 1500));
        $this->assertSame(1, $this->sourceCallsCount);

        $this->clock->sleep(1);
        $this->clock->sleep(0.5);
        $mapLive->refreshMap();
        $this->assertSame(1, $this->sourceCallsCount);

        $this->clock->sleep(0.5);
        $mapLive->refreshMap();
        $this->assertSame(2, $this->sourceCallsCount);
    }

    public function testLoweringTheRefreshIntervalAppliesAtOnce(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration(refreshIntervalInMilliseconds: 3_600_000));
        $this->assertSame(1, $this->sourceCallsCount);

        $this->mutableSource->replaceMapConfigurations([
            $this->buildMapConfiguration(refreshIntervalInMilliseconds: 1000),
        ]);
        $this->clock->sleep(2);
        $mapLive->refreshMap();

        $this->assertSame(2, $this->sourceCallsCount);
    }

    /**
     * @param array<string, mixed> $mapConfiguration
     */
    private function openPage(array $mapConfiguration): MapLive
    {
        $this->mutableSource->replaceMapConfigurations([$mapConfiguration]);

        $sourceHttpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            ++$this->sourceCallsCount;

            if ($this->sourceIsFailing || self::FAILING_SOURCE_URL === $url) {
                return new MockResponse('', ['http_code' => 503]);
            }

            return new MockResponse(json_encode(['lat' => 48.1, 'lng' => 2.1], JSON_THROW_ON_ERROR));
        });

        $mapConfigBuilder = new MapConfigBuilder(
            $this->mutableSource,
            $sourceHttpClient,
            new FrenchHolidayCalculator(),
            new NullLogger(),
        );

        $mapLive = new MapLive($mapConfigBuilder, new NullLogger(), $this->geolocatedObjectsPool);
        $mapLive->mapName = self::MAP_NAME;
        $mapLive->getMap();

        return $mapLive;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMapConfiguration(
        ?int $maxAgeInSeconds = self::DEFAULT_MAX_AGE_IN_SECONDS,
        string $sourceUrl = self::WORKING_SOURCE_URL,
        int $refreshIntervalInMilliseconds = self::REFRESH_INTERVAL_IN_MILLISECONDS,
    ): array {
        $mapConfiguration = [
            'mapName' => self::MAP_NAME,
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => $refreshIntervalInMilliseconds,
            'time_ranges' => [],
            'objects' => [
                [
                    'name' => self::OBJECT_NAME,
                    'url' => $sourceUrl,
                    'latitude_json_path' => 'lat',
                    'longitude_json_path' => 'lng',
                ],
            ],
        ];

        if (null !== $maxAgeInSeconds) {
            $mapConfiguration['last_known_position_max_age'] = $maxAgeInSeconds;
        }

        return $mapConfiguration;
    }

    /**
     * @return list<string>
     */
    private function getMarkerIds(MapLive $mapLive): array
    {
        return array_column($mapLive->getMap()->toArray()['markers'], 'id');
    }
}
