<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\GeolocationSourceFailure;
use App\Model\GeolocationSourceStatus;
use App\Service\GeolocationSourceStatusStore;
use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Twig\Components\MapLive;
use Psr\Log\NullLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveSourceStatusTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use MapLiveBuildingTrait;

    private const string MAP_NAME = 'source_status_map';
    private const string OBJECT_NAME = 'Tracked vehicle';
    private const string SOURCE_URL = 'https://source-status.test/position';
    private const string SECRET_QUERY_VALUE = 'secret-api-key-7d1e90';
    private const int REFRESH_INTERVAL_IN_MILLISECONDS = 5000;

    private MutableMapConfigurationSource $mutableSource;
    private ClockInterface $clock;
    private GeolocationSourceStatusStore $statusStore;
    private int $sourceHttpStatusCode = 200;
    private int $sourceCallsCount = 0;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->useClearedGeolocatedObjectsPool();

        $this->clock = static::mockTime(new \DateTimeImmutable('2026-03-10 10:00:00'));
        $this->statusStore = new GeolocationSourceStatusStore($this->geolocatedObjectsPool, new NullLogger(), $this->clock);
        $this->sourceHttpStatusCode = 200;
        $this->sourceCallsCount = 0;
        $this->mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
    }

    public function testReceivedPositionIsRecordedWithItsDate(): void
    {
        $this->openPage($this->buildMapConfiguration());

        $status = $this->findStatus();
        $this->assertFalse($status->isFailing());
        $this->assertNotNull($status->lastReceivedPosition);
        $this->assertEqualsWithDelta(48.1, $status->lastReceivedPosition->latitude, 0.0001);
        $this->assertSame($this->clock->now()->getTimestamp(), $status->lastReceivedPosition->dateTime?->getTimestamp());
    }

    public function testHttpErrorIsRecordedWithItsStatusCodeAndItsStartDate(): void
    {
        $failureStart = $this->clock->now()->getTimestamp();
        $this->sourceHttpStatusCode = 401;

        $this->openPage($this->buildMapConfiguration());

        $status = $this->findStatus();
        $this->assertTrue($status->isFailing());
        $this->assertSame(GeolocationSourceFailure::HttpStatus, $status->lastFailure);
        $this->assertSame(401, $status->lastFailureHttpStatusCode);
        $this->assertSame($failureStart, $status->failingSince?->getTimestamp());
        $this->assertNull($status->lastReceivedPosition);
    }

    public function testSecondFailureKeepsTheStartOfTheFailingPeriod(): void
    {
        $failureStart = $this->clock->now()->getTimestamp();
        $this->sourceHttpStatusCode = 503;
        $mapLive = $this->openPage($this->buildMapConfiguration());

        $this->clock->sleep(720);
        $mapLive->refreshMap();

        $status = $this->findStatus();
        $this->assertSame($failureStart, $status->failingSince?->getTimestamp());
        $this->assertSame(2, $this->sourceCallsCount);
    }

    public function testSuccessAfterFailuresClearsTheFailureAndKeepsTheNewPosition(): void
    {
        $this->sourceHttpStatusCode = 503;
        $mapLive = $this->openPage($this->buildMapConfiguration());
        $this->assertTrue($this->findStatus()->isFailing());

        $this->sourceHttpStatusCode = 200;
        $this->clock->sleep(60);
        $mapLive->refreshMap();

        $status = $this->findStatus();
        $this->assertFalse($status->isFailing());
        $this->assertNull($status->lastFailure);
        $this->assertSame($this->clock->now()->getTimestamp(), $status->lastReceivedPosition?->dateTime?->getTimestamp());
    }

    public function testFailureAfterASuccessKeepsTheLastReceivedPosition(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration());
        $receivedAt = $this->clock->now()->getTimestamp();

        $this->sourceHttpStatusCode = 500;
        $this->clock->sleep(60);
        $mapLive->refreshMap();

        $status = $this->findStatus();
        $this->assertTrue($status->isFailing());
        $this->assertSame($receivedAt, $status->lastReceivedPosition?->dateTime?->getTimestamp());
    }

    public function testFreshCachedPositionDoesNotRewriteTheStatus(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration());
        $firstStatus = $this->findStatus();

        $this->clock->sleep(2);
        $mapLive->refreshMap();

        $this->assertSame(1, $this->sourceCallsCount);
        $this->assertEquals($firstStatus, $this->findStatus());
    }

    public function testSimulationObjectRecordsAReceivedPosition(): void
    {
        $this->openPage($this->buildMapConfiguration(isSimulation: true));

        $status = $this->findStatus();
        $this->assertFalse($status->isFailing());
        $this->assertNotNull($status->lastReceivedPosition);
        $this->assertSame($this->clock->now()->getTimestamp(), $status->lastReceivedPosition->dateTime?->getTimestamp());
        $this->assertSame(0, $this->sourceCallsCount);
    }

    public function testSimulationObjectKeepsItsReceivedPositionDateForAMinute(): void
    {
        $mapLive = $this->openPage($this->buildMapConfiguration(isSimulation: true));
        $firstReceivedTimestamp = $this->clock->now()->getTimestamp();

        $this->clock->sleep(30);
        $mapLive->refreshMap();
        $timestampAfterThirtySeconds = $this->findReceivedPositionTimestamp();

        $this->clock->sleep(30);
        $mapLive->refreshMap();
        $timestampAfterAMinute = $this->findReceivedPositionTimestamp();

        $this->assertSame($firstReceivedTimestamp, $timestampAfterThirtySeconds);
        $this->assertSame($this->clock->now()->getTimestamp(), $timestampAfterAMinute);
    }

    public function testNothingStoredByThePoolContainsTheUrlNorTheQueryParameterValue(): void
    {
        $this->sourceHttpStatusCode = 401;
        $mapLive = $this->openPage($this->buildMapConfiguration());
        $this->sourceHttpStatusCode = 200;
        $this->clock->sleep(60);
        $mapLive->refreshMap();
        $this->sourceHttpStatusCode = 401;
        $this->clock->sleep(60);
        $mapLive->refreshMap();

        $this->assertStringNotContainsString(self::SECRET_QUERY_VALUE, serialize($this->findStatus()));
        $this->assertStringNotContainsString('source-status.test', serialize($this->findStatus()));

        $storedContent = $this->readEveryFileOfThePools();
        $this->assertNotSame('', $storedContent);
        $this->assertStringNotContainsString(self::SECRET_QUERY_VALUE, $storedContent);
        $this->assertStringNotContainsString('source-status.test', $storedContent);
    }

    private function findReceivedPositionTimestamp(): ?int
    {
        return $this->findStatus()->lastReceivedPosition?->dateTime?->getTimestamp();
    }

    private function findStatus(): GeolocationSourceStatus
    {
        $sourceStatusKey = MapConfigBuilderFactory::build($this->mutableSource)
            ->buildMapConfig(self::MAP_NAME)
            ->geolocatableObjects[0]
            ->sourceStatusKey;
        $status = $this->statusStore->find($sourceStatusKey);
        $this->assertInstanceOf(GeolocationSourceStatus::class, $status);

        return $status;
    }

    /**
     * @param array<string, mixed> $mapConfiguration
     */
    private function openPage(array $mapConfiguration): MapLive
    {
        $this->mutableSource->replaceMapConfigurations([$mapConfiguration]);

        $sourceHttpClient = new MockHttpClient(function (): MockResponse {
            ++$this->sourceCallsCount;

            if (200 !== $this->sourceHttpStatusCode) {
                return new MockResponse('', ['http_code' => $this->sourceHttpStatusCode]);
            }

            return new MockResponse(json_encode(['lat' => 48.1, 'lng' => 2.1], JSON_THROW_ON_ERROR));
        });

        $mapLive = $this->buildMapLive($this->mutableSource, $sourceHttpClient, new NullLogger(), self::MAP_NAME);
        $this->openMapPage($mapLive);

        return $mapLive;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMapConfiguration(bool $isSimulation = false): array
    {
        $object = ['name' => self::OBJECT_NAME];
        if ($isSimulation) {
            $object['enable_sandbox'] = true;
        } else {
            $object['url'] = self::SOURCE_URL;
            $object['query_params'] = ['api_key' => self::SECRET_QUERY_VALUE];
            $object['latitude_json_path'] = 'lat';
            $object['longitude_json_path'] = 'lng';
        }

        return [
            'mapName' => self::MAP_NAME,
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => self::REFRESH_INTERVAL_IN_MILLISECONDS,
            'time_ranges' => [],
            'objects' => [$object],
        ];
    }

    private function readEveryFileOfThePools(): string
    {
        $cacheDirectory = static::getContainer()->getParameter('kernel.cache_dir');
        $this->assertIsString($cacheDirectory);
        $poolsDirectory = $cacheDirectory . '/pools';
        $storedContent = '';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($poolsDirectory, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile()) {
                $storedContent .= file_get_contents($file->getPathname());
            }
        }

        return $storedContent;
    }
}
