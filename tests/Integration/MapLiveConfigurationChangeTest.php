<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\MapConfig;
use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Twig\Components\MapLive;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveConfigurationChangeTest extends KernelTestCase
{
    use MapLiveBuildingTrait;

    private const MAP_NAME = 'configuration_change_map';
    private const INITIAL_CUSTOM_MESSAGE = 'Initial message';
    private const UPDATED_CUSTOM_MESSAGE = 'Updated message';
    private const FIRST_OBJECT_NAME = 'First Object';
    private const SECOND_OBJECT_NAME = 'Second Object';
    private const SECRET_API_KEY = 'secret-api-key-4f9c2b';
    private const SOURCE_PASSWORD = 'S3cretPass';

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

        $this->useClearedGeolocatedObjectsPool();

        $this->requestedUrls = [];
        $this->logger = new BufferingLogger();
        $this->mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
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
        $this->assertSame([self::FIRST_OBJECT_NAME, self::SECOND_OBJECT_NAME], $this->getMarkerIds($this->mapLive));

        $this->mutableSource->replaceMapConfigurations([
            $this->buildMapConfiguration(self::INITIAL_CUSTOM_MESSAGE, [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)]),
        ]);
        $this->mapLive->refreshMap();

        $this->assertSame([self::FIRST_OBJECT_NAME], $this->getMarkerIds($this->mapLive));
        $this->assertTrue($this->mapLive->hasMarkers);
    }

    public function testValuesOfAWrongTypeGiveTheDefaultsAndTheRefreshAnswersAtEveryCall(): void
    {
        $this->openPageOn(
            [
                $this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL),
                [...$this->buildObjectConfiguration('ignored', self::FIRST_SOURCE_URL), 'name' => 42],
            ],
            overriddenMapValues: ['refresh_interval' => '5000', 'default_latitude' => '48.8575'],
            asksForThePositions: false,
        );

        $this->assertSame(5000, $this->mapLive->refreshInterval);
        $warningMessagesOfThePageOpening = $this->findWarningMessages($this->logger->cleanLogs());
        $this->assertCount(3, $warningMessagesOfThePageOpening);
        $this->assertStringStartsWith(sprintf('Map "%1$s": configuration warning: Carte « %1$s », default_latitude : ', self::MAP_NAME), $warningMessagesOfThePageOpening[0]);
        $this->assertStringStartsWith(sprintf('Map "%1$s": configuration warning: Carte « %1$s », refresh_interval : ', self::MAP_NAME), $warningMessagesOfThePageOpening[1]);
        $this->assertStringStartsWith(sprintf('Map "%1$s": configuration warning: Carte « %1$s », objects[1].name : ', self::MAP_NAME), $warningMessagesOfThePageOpening[2]);

        $this->mapLive->refreshMap();
        $this->mapLive->refreshMap();

        $this->assertSame([self::FIRST_OBJECT_NAME], $this->getMarkerIds($this->mapLive));
        $this->logger->cleanLogs();
    }

    public function testRefreshAfterTheConfigurationIsReplacedByAnotherFaultyValueLogsItsWarning(): void
    {
        $this->openPageOn(
            [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)],
            overriddenMapValues: ['refresh_interval' => '5000'],
            asksForThePositions: false,
        );
        $this->logger->cleanLogs();

        $this->mutableSource->replaceMapConfigurations([
            [
                ...$this->buildMapConfiguration(self::INITIAL_CUSTOM_MESSAGE, [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)]),
                'default_latitude' => '48.8575',
            ],
        ]);
        $this->mapLive->refreshMap();

        $warningMessages = $this->findWarningMessages($this->logger->cleanLogs());
        $this->assertCount(1, $warningMessages);
        $this->assertStringStartsWith(sprintf('Map "%1$s": configuration warning: Carte « %1$s », default_latitude : ', self::MAP_NAME), $warningMessages[0]);
    }

    public function testSourceAnsweringACoordinateOutOfRangePlacesNoMarker(): void
    {
        $answerLatitudeOutOfRange = static fn(string $requestedUrl): MockResponse => new MockResponse('{"lat": 123.4, "lng": 2.1}');

        $this->openPageOn(
            [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)],
            sourceResponder: $answerLatitudeOutOfRange,
        );

        $this->assertSame([], $this->getMarkerIds($this->mapLive));
        $this->assertCount(1, $this->findCriticalLogs($this->logger->cleanLogs()));
    }

    public function testRefreshOnDeletedMapDoesNotThrowAndShowsNoData(): void
    {
        $this->openPageOn([$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL)], self::INITIAL_CUSTOM_MESSAGE);
        $this->assertNotEmpty($this->getMarkerIds($this->mapLive));

        $this->mutableSource->replaceMapConfigurations([]);
        $this->mapLive->refreshMap();

        $this->assertFalse($this->mapLive->hasMarkers);
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $this->mapLive->customMessage);
        $this->assertSame([], $this->getMarkerIds($this->mapLive));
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

    public function testRejectedApiKeyLogsTheStatusCodeWithoutTheKeyEchoedInTheErrorBody(): void
    {
        $answerUnauthorizedEchoingTheKey = static fn(string $requestedUrl): MockResponse => new MockResponse(
            json_encode(['detail' => sprintf('Invalid API key %s', self::SECRET_API_KEY)], JSON_THROW_ON_ERROR),
            [
                'http_code' => 401,
                'response_headers' => ['content-type' => 'application/problem+json'],
            ],
        );

        $this->openPageOn(
            [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL, ['api_key' => self::SECRET_API_KEY])],
            sourceResponder: $answerUnauthorizedEchoingTheKey,
        );

        $logs = $this->logger->cleanLogs();
        $criticalLogs = $this->findCriticalLogs($logs);
        $this->assertCount(1, $criticalLogs);
        [, $criticalMessage, $criticalContext] = $criticalLogs[0];
        $this->assertStringContainsString(self::FIRST_OBJECT_NAME, $criticalMessage);
        $this->assertStringContainsString('HTTP status 401', $criticalMessage);
        $this->assertSame(self::FIRST_SOURCE_URL, $criticalContext['url']);
        $this->assertArrayNotHasKey('reason', $criticalContext);
        $this->assertLogsNeverContainTheSecretApiKey($logs);
    }

    public function testUnexpectedErrorLogsItsClassWithoutItsMessageNorTheExceptionObject(): void
    {
        $failWithAMessageQuotingTheRequestedUrl = static fn(string $requestedUrl): MockResponse => throw new RuntimeException(sprintf('Unexpected failure for "%s"', $requestedUrl));

        $this->openPageOn(
            [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL, ['apikey' => self::SECRET_API_KEY])],
            sourceResponder: $failWithAMessageQuotingTheRequestedUrl,
        );

        $this->assertStringContainsString(self::SECRET_API_KEY, $this->requestedUrls[0]);
        $logs = $this->logger->cleanLogs();
        $criticalLogs = $this->findCriticalLogs($logs);
        $this->assertCount(1, $criticalLogs);
        [, $criticalMessage, $criticalContext] = $criticalLogs[0];
        $this->assertStringContainsString(self::FIRST_OBJECT_NAME, $criticalMessage);
        $this->assertStringContainsString(RuntimeException::class, $criticalMessage);
        $this->assertStringNotContainsString('Unexpected failure', $criticalMessage);
        $this->assertSame(self::FIRST_SOURCE_URL, $criticalContext['url']);
        $this->assertLogsNeverContainTheSecretApiKey($logs);
    }

    public function testTransportErrorLogsItsClassWithoutTheMessage(): void
    {
        $configuredUrlWithQueryString = self::FIRST_SOURCE_URL . '?format=json';
        $failToResolveHost = static fn(string $requestedUrl): MockResponse => new MockResponse(
            '',
            ['error' => sprintf('Could not resolve host for "%s".', $requestedUrl)],
        );

        $this->openPageOn(
            [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, $configuredUrlWithQueryString, ['api_key' => self::SECRET_API_KEY])],
            sourceResponder: $failToResolveHost,
        );

        $this->assertStringContainsString(self::SECRET_API_KEY, $this->requestedUrls[0]);
        $logs = $this->logger->cleanLogs();
        $criticalLogs = $this->findCriticalLogs($logs);
        $this->assertCount(1, $criticalLogs);
        [, $criticalMessage, $criticalContext] = $criticalLogs[0];
        $this->assertStringContainsString(self::FIRST_OBJECT_NAME, $criticalMessage);
        $this->assertStringContainsString('TransportException', $criticalMessage);
        $this->assertSame(self::FIRST_SOURCE_URL . '?[redacted]', $criticalContext['url']);
        $this->assertArrayNotHasKey('reason', $criticalContext);
        $this->assertStringNotContainsString('Could not resolve host', json_encode($logs, JSON_THROW_ON_ERROR));
        $this->assertLogsNeverContainTheSecretApiKey($logs);
    }

    /**
     * @param array<string, string> $queryParameters
     */
    #[DataProvider('urlWithCharacterStoppingTheRedactionProvider')]
    public function testTransportErrorLogsNoSecretAfterASpaceOrAQuoteOfTheUrl(string $configuredUrl, array $queryParameters): void
    {
        $failToResolveHost = static fn(string $requestedUrl): MockResponse => new MockResponse(
            '',
            ['error' => sprintf('Could not resolve host for "%s".', $requestedUrl)],
        );

        $this->openPageOn(
            [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, $configuredUrl, $queryParameters)],
            sourceResponder: $failToResolveHost,
        );

        $this->assertStringContainsString(self::SECRET_API_KEY, $this->requestedUrls[0]);
        $logs = $this->logger->cleanLogs();
        $criticalLogs = $this->findCriticalLogs($logs);
        $this->assertCount(1, $criticalLogs);
        [, , $criticalContext] = $criticalLogs[0];
        $this->assertSame(self::FIRST_SOURCE_URL . '?[redacted]', $criticalContext['url']);
        $this->assertArrayNotHasKey('reason', $criticalContext);
        $this->assertStringNotContainsString('Could not resolve host', json_encode($logs, JSON_THROW_ON_ERROR));
        $this->assertLogsNeverContainTheSecretApiKey($logs);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function urlWithCharacterStoppingTheRedactionProvider(): iterable
    {
        yield 'space before the key in the configured url' => [self::FIRST_SOURCE_URL . '?label=My Van&api_key=' . self::SECRET_API_KEY, []];
        yield 'double quote before the key in the configured url' => [self::FIRST_SOURCE_URL . '?label="van"&api_key=' . self::SECRET_API_KEY, []];
        yield 'single quote before the key in the configured url' => [self::FIRST_SOURCE_URL . "?label=O'Brien&api_key=" . self::SECRET_API_KEY, []];
        yield 'single quote in the configured url, key in the query parameters' => [self::FIRST_SOURCE_URL . "?label=O'Brien", ['api_key' => self::SECRET_API_KEY]];
    }

    public function testFailedFetchLogsTheUrlWithoutItsUserNameAndPassword(): void
    {
        $answerServerError = static fn(string $requestedUrl): MockResponse => new MockResponse('{}', ['http_code' => 500]);

        $this->openPageOn(
            [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, 'https://tracker:' . self::SOURCE_PASSWORD . '@a.test/position')],
            sourceResponder: $answerServerError,
        );

        $this->assertSame([self::FIRST_SOURCE_URL], $this->requestedUrls);
        $logs = $this->logger->cleanLogs();
        $criticalLogs = $this->findCriticalLogs($logs);
        $this->assertCount(1, $criticalLogs);
        $this->assertSame('https://[redacted]@a.test/position', $criticalLogs[0][2]['url']);
        $this->assertStringNotContainsString(self::SOURCE_PASSWORD, json_encode($logs, JSON_THROW_ON_ERROR));
    }

    public function testUrlRefusedByTheHttpClientLogsItsClassWithoutTheMessage(): void
    {
        $urlWithAPortOutOfRange = 'https://tracker:' . self::SOURCE_PASSWORD . '@a.test:99999/position';

        $this->openPageOn([$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, $urlWithAPortOutOfRange)]);

        $this->assertSame([], $this->requestedUrls);
        $logs = $this->logger->cleanLogs();
        $criticalLogs = $this->findCriticalLogs($logs);
        $this->assertCount(1, $criticalLogs);
        $this->assertArrayNotHasKey('reason', $criticalLogs[0][2]);
        $this->assertStringNotContainsString('Malformed URL', json_encode($logs, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(self::SOURCE_PASSWORD, json_encode($logs, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $sourceAnswer
     */
    #[DataProvider('unreadablePositionProvider')]
    public function testUnreadablePositionLogsTheObjectTheMapAndTheProblemWithoutAnyReceivedKeyNorValue(array $sourceAnswer, string $expectedProblem): void
    {
        $this->openPageOn(
            [$this->buildObjectConfiguration(self::FIRST_OBJECT_NAME, self::FIRST_SOURCE_URL . '?format=json')],
            sourceResponder: static fn(string $requestedUrl): MockResponse => new MockResponse(json_encode($sourceAnswer, JSON_THROW_ON_ERROR)),
        );

        $this->assertSame(
            [[
                'critical',
                sprintf('Unreadable position of object "%s" on map "%s": %s', self::FIRST_OBJECT_NAME, self::MAP_NAME, $expectedProblem),
                ['url' => self::FIRST_SOURCE_URL . '?[redacted]', 'method' => 'GET'],
            ]],
            $this->findCriticalLogs($this->logger->cleanLogs()),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unreadablePositionProvider(): iterable
    {
        yield 'missing key' => [[self::SECRET_API_KEY => 48.1, 'lng' => 2.2], 'Invalid coordinate path: segment "lat" of path "lat" not found'];
        yield 'text instead of the latitude' => [['lat' => self::SECRET_API_KEY, 'lng' => 2.2], 'Invalid coordinate: the latitude is not a number (type received: string)'];
        yield 'null instead of the longitude' => [['lat' => 48.1, 'lng' => null], 'Invalid coordinate: the longitude is not a number (type received: null)'];
        yield 'neither coordinate is a number' => [
            ['lat' => null, 'lng' => [self::SECRET_API_KEY]],
            'Invalid coordinate: the latitude is not a number (type received: null), the longitude is not a number (type received: array)',
        ];
        yield 'latitude out of range' => [['lat' => 4810.5, 'lng' => 2.2], 'Invalid coordinate: the latitude is out of range (-90 to 90)'];
        yield 'longitude out of range' => [['lat' => 48.1, 'lng' => 2205.5], 'Invalid coordinate: the longitude is out of range (-180 to 180)'];
    }

    /**
     * @param list<array<string, mixed>> $objectConfigurations
     * @param (Closure(string): MockResponse)|null $sourceResponder
     * @param array<string, mixed> $overriddenMapValues
     * @param bool $asksForThePositions false keeps the first render alone, without the positions request that follows it in a browser
     */
    private function openPageOn(
        array $objectConfigurations,
        string $customMessage = self::INITIAL_CUSTOM_MESSAGE,
        ?Closure $sourceResponder = null,
        array $overriddenMapValues = [],
        bool $asksForThePositions = true,
    ): void {
        $this->mutableSource->replaceMapConfigurations([
            [...$this->buildMapConfiguration($customMessage, $objectConfigurations), ...$overriddenMapValues],
        ]);

        $sourceResponder ??= $this->answerWithThePositionOfTheRequestedSource(...);
        $recordingHttpClient = new MockHttpClient(function (string $method, string $url) use ($sourceResponder): MockResponse {
            $this->requestedUrls[] = $url;

            return $sourceResponder($url);
        });

        $this->mapLive = $this->buildMapLive($this->mutableSource, $recordingHttpClient, $this->logger, self::MAP_NAME);
        if ($asksForThePositions) {
            $this->openMapPage($this->mapLive);
        } else {
            $this->mapLive->getMap();
        }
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
     * @param array<string, string> $queryParameters
     *
     * @return array<string, mixed>
     */
    private function buildObjectConfiguration(string $name, string $url, array $queryParameters = []): array
    {
        return [
            'name' => $name,
            'url' => $url,
            'query_params' => $queryParameters,
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ];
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

    /**
     * @param array<array{0: string, 1: string, 2: array<string, mixed>}> $logs
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function findCriticalLogs(array $logs): array
    {
        return array_values(array_filter(
            $logs,
            static fn(array $log): bool => 'critical' === $log[0],
        ));
    }

    /**
     * @param array<array{0: string, 1: string, 2: array<string, mixed>}> $logs
     *
     * @return list<string>
     */
    private function findWarningMessages(array $logs): array
    {
        $warningLogs = array_filter($logs, static fn(array $log): bool => 'warning' === $log[0]);

        return array_values(array_column($warningLogs, 1));
    }

    /**
     * @param array<array{0: string, 1: string, 2: array<string, mixed>}> $logs
     */
    private function assertLogsNeverContainTheSecretApiKey(array $logs): void
    {
        foreach ($logs as [, , $context]) {
            foreach ($context as $contextValue) {
                $this->assertIsNotObject($contextValue, 'An object in the log context can carry the API key out of sight of json_encode.');
            }
        }

        $this->assertStringNotContainsString(self::SECRET_API_KEY, json_encode($logs, JSON_THROW_ON_ERROR));
    }
}
