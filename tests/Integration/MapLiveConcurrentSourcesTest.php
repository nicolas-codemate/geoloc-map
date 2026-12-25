<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Twig\Components\MapLive;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveConcurrentSourcesTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use MapLiveBuildingTrait;

    private const MAP_NAME = 'concurrent_sources_map';
    private const FIRST_OBJECT_NAME = 'First vehicle';
    private const SECOND_OBJECT_NAME = 'Second vehicle';

    /**
     * @var list<string>
     */
    private array $timingOutSourceUrls = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->timingOutSourceUrls = [];

        $this->useClearedGeolocatedObjectsPool();
    }

    public function testOneSourceDownLeavesTheMarkerOfTheOtherSource(): void
    {
        $sourceHttpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            if (self::FIRST_SOURCE_URL === $url) {
                return new MockResponse('', ['error' => 'Could not resolve host']);
            }

            return $this->answerWithThePositionOfTheRequestedSource($url);
        });
        $mapLive = $this->buildMapLiveOnTwoSources($sourceHttpClient);

        $this->openMapPage($mapLive);

        $this->assertSame([self::SECOND_OBJECT_NAME], $this->getMarkerIds($mapLive));
        $this->assertTrue($mapLive->hasMarkers);
    }

    public function testEveryRequestIsStartedBeforeTheFirstAnswerIsRead(): void
    {
        $events = [];
        $sourceHttpClient = new MockHttpClient(function (string $method, string $url) use (&$events): MockResponse {
            $events[] = 'request ' . $url;

            $positionBody = json_encode(['lat' => 48.1, 'lng' => 2.1], JSON_THROW_ON_ERROR);
            $bodyChunks = (static function () use (&$events, $url, $positionBody): \Generator {
                $events[] = 'read ' . $url;

                yield $positionBody;
            })();

            return new MockResponse($bodyChunks);
        });
        $mapLive = $this->buildMapLiveOnTwoSources($sourceHttpClient);

        $this->openMapPage($mapLive);

        $this->assertSame(
            [
                'request ' . self::FIRST_SOURCE_URL,
                'request ' . self::SECOND_SOURCE_URL,
                'read ' . self::FIRST_SOURCE_URL,
                'read ' . self::SECOND_SOURCE_URL,
            ],
            $events,
        );
        $this->assertSame([self::FIRST_OBJECT_NAME, self::SECOND_OBJECT_NAME], $this->getMarkerIds($mapLive));
    }

    public function testSourceRequestsCarryTheFiveSecondsLimit(): void
    {
        $capturedOptions = [];
        $sourceHttpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedOptions): MockResponse {
            $capturedOptions[] = $options;

            return $this->answerWithThePositionOfTheRequestedSource($url);
        });
        $mapLive = $this->buildMapLiveOnTwoSources($sourceHttpClient);

        $this->openMapPage($mapLive);

        $this->assertCount(2, $capturedOptions);
        foreach ($capturedOptions as $options) {
            $this->assertEquals(MapConfigBuilder::SOURCE_TIMEOUT_IN_SECONDS, $options['timeout']);
            $this->assertEquals(MapConfigBuilder::SOURCE_TIMEOUT_IN_SECONDS, $options['max_duration']);
        }
    }

    public function testSourceTimingOutFallsBackToTheLastKnownPosition(): void
    {
        $clock = static::mockTime(new \DateTimeImmutable('2026-03-10 10:00:00'));
        // The container pool expires entries on real time: this pool follows the mocked clock.
        $this->geolocatedObjectsPool = new ArrayAdapter(clock: $clock);
        $sourceHttpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            if (in_array($url, $this->timingOutSourceUrls, true)) {
                return new MockResponse('', ['error' => 'Idle timeout reached for "' . $url . '".']);
            }

            return $this->answerWithThePositionOfTheRequestedSource($url);
        });
        $mapLive = $this->buildMapLiveOnTwoSources($sourceHttpClient);
        $this->openMapPage($mapLive);
        $this->assertSame([self::FIRST_OBJECT_NAME, self::SECOND_OBJECT_NAME], $this->getMarkerIds($mapLive));

        $this->timingOutSourceUrls = [self::FIRST_SOURCE_URL];
        $clock->sleep(6);
        $mapLive->refreshMap();

        $this->assertSame([self::FIRST_OBJECT_NAME, self::SECOND_OBJECT_NAME], $this->getMarkerIds($mapLive));
        $this->assertTrue($mapLive->hasMarkers);
    }

    public function testFailureWhileTheSecondObjectIsLookedUpLeavesWithItsOwnException(): void
    {
        $positionLookupFailure = new \RuntimeException('The position cache cannot be read');
        $this->geolocatedObjectsPool = $this->buildPoolFailingFromTheSecondPositionLookup($positionLookupFailure);
        $sourceHttpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"error":"down"}', ['http_code' => 500]));
        $mapLive = $this->buildMapLiveOnTwoSources($sourceHttpClient);

        $escapedException = $this->catchWhatOpeningTheMapPageThrows($mapLive);

        $this->assertSame($positionLookupFailure, $escapedException);
    }

    public function testFailureWhileTheFirstSourceFailureIsLoggedLeavesWithItsOwnException(): void
    {
        $loggingFailure = new \RuntimeException('The log stream cannot be opened');
        $sourceHttpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"error":"down"}', ['http_code' => 500]));
        $mapLive = $this->buildMapLiveOnTwoSources($sourceHttpClient, $this->buildLoggerFailingOnCriticalRecords($loggingFailure));

        $escapedException = $this->catchWhatOpeningTheMapPageThrows($mapLive);

        $this->assertSame($loggingFailure, $escapedException);
    }

    private function catchWhatOpeningTheMapPageThrows(MapLive $mapLive): ?\Throwable
    {
        try {
            $this->openMapPage($mapLive);
        } catch (\Throwable $escapedException) {
            return $escapedException;
        }

        return null;
    }

    private function buildPoolFailingFromTheSecondPositionLookup(\RuntimeException $positionLookupFailure): ArrayAdapter
    {
        return new class($positionLookupFailure) extends ArrayAdapter {
            private int $positionLookupsCount = 0;

            public function __construct(private readonly \RuntimeException $positionLookupFailure)
            {
                parent::__construct();
            }

            public function getItem(mixed $key): CacheItem
            {
                if (str_starts_with($key, 'geoloc_position_') && ++$this->positionLookupsCount >= 2) {
                    throw $this->positionLookupFailure;
                }

                return parent::getItem($key);
            }
        };
    }

    private function buildLoggerFailingOnCriticalRecords(\RuntimeException $loggingFailure): LoggerInterface
    {
        return new class($loggingFailure) extends AbstractLogger {
            public function __construct(private readonly \RuntimeException $loggingFailure)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (LogLevel::CRITICAL === $level) {
                    throw $this->loggingFailure;
                }
            }
        };
    }

    private function buildMapLiveOnTwoSources(MockHttpClient $sourceHttpClient, LoggerInterface $logger = new NullLogger()): MapLive
    {
        $mapConfigurationSource = new JsonMapConfigurationSource([
            [
                'mapName' => self::MAP_NAME,
                'default_latitude' => 48.8575,
                'default_longitude' => 2.3514,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'time_ranges' => [],
                'objects' => [
                    [
                        'name' => self::FIRST_OBJECT_NAME,
                        'url' => self::FIRST_SOURCE_URL,
                        'latitude_json_path' => 'lat',
                        'longitude_json_path' => 'lng',
                    ],
                    [
                        'name' => self::SECOND_OBJECT_NAME,
                        'url' => self::SECOND_SOURCE_URL,
                        'latitude_json_path' => 'lat',
                        'longitude_json_path' => 'lng',
                    ],
                ],
            ],
        ]);

        return $this->buildMapLive($mapConfigurationSource, $sourceHttpClient, $logger, self::MAP_NAME);
    }
}
