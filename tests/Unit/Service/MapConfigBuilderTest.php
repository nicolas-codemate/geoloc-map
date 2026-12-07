<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Model\MapConfig;
use App\Model\MapConfigInterface;
use App\Service\FrenchHolidayCalculator;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class MapConfigBuilderTest extends TestCase
{
    private FrenchHolidayCalculator $holidayCalculator;
    private HttpClientInterface $httpClient;

    protected function setUp(): void
    {
        $this->holidayCalculator = new FrenchHolidayCalculator();
        $this->httpClient = $this->createStub(HttpClientInterface::class);
    }

    public function testBuildMapConfigWithCustomMessage(): void
    {
        $geolocObjects = [
            [
                'mapName' => 'test_map',
                'default_latitude' => 48.8575,
                'default_longitude' => 2.3514,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'custom_message' => 'Service indisponible actuellement',
                'objects' => [],
            ],
        ];

        $builder = new MapConfigBuilder(
            new JsonMapConfigurationSource($geolocObjects),
            $this->httpClient,
            $this->holidayCalculator,
            new NullLogger()
        );

        $config = $builder->buildMapConfig('test_map');

        $this->assertSame('Service indisponible actuellement', $config->customMessage);
    }

    public function testBuildMapConfigWithDefaultMessageWhenCustomMessageNotProvided(): void
    {
        $geolocObjects = [
            [
                'mapName' => 'test_map',
                'default_latitude' => 48.8575,
                'default_longitude' => 2.3514,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'objects' => [],
            ],
        ];

        $builder = new MapConfigBuilder(
            new JsonMapConfigurationSource($geolocObjects),
            $this->httpClient,
            $this->holidayCalculator,
            new NullLogger()
        );

        $config = $builder->buildMapConfig('test_map');

        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $config->customMessage);
    }

    public function testBuildMapConfigIgnoresInvalidCustomMessageTypes(): void
    {
        $geolocObjects = [
            [
                'mapName' => 'test_map',
                'default_latitude' => 48.8575,
                'default_longitude' => 2.3514,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'custom_message' => ['invalid', 'array'],
                'objects' => [],
            ],
        ];

        $builder = new MapConfigBuilder(
            new JsonMapConfigurationSource($geolocObjects),
            $this->httpClient,
            $this->holidayCalculator,
            new NullLogger()
        );

        $config = $builder->buildMapConfig('test_map');

        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $config->customMessage);
    }

    public function testBuildMapConfigWithEmptyCustomMessage(): void
    {
        $geolocObjects = [
            [
                'mapName' => 'test_map',
                'default_latitude' => 48.8575,
                'default_longitude' => 2.3514,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'custom_message' => '',
                'objects' => [],
            ],
        ];

        $builder = new MapConfigBuilder(
            new JsonMapConfigurationSource($geolocObjects),
            $this->httpClient,
            $this->holidayCalculator,
            new NullLogger()
        );

        $config = $builder->buildMapConfig('test_map');

        // Empty string is a valid custom message (customer might want to show nothing)
        $this->assertSame('', $config->customMessage);
    }

    public function testCompanyFleetExampleAppliesItsWeekdayAndSaturdayRanges(): void
    {
        $timeRangeContainer = $this->buildExampleMapConfig('GEOLOC_OBJECTS.example.json', 'company_fleet')->timeRangeContainer;

        $this->assertFalse($timeRangeContainer->matches(new DatePoint('2025-06-09 07:30')), 'Monday before opening');
        $this->assertTrue($timeRangeContainer->matches(new DatePoint('2025-06-09 09:00')), 'Monday during the day');
        $this->assertFalse($timeRangeContainer->matches(new DatePoint('2025-06-09 18:30')), 'Monday after closing');
        $this->assertTrue($timeRangeContainer->matches(new DatePoint('2025-06-14 10:00')), 'Saturday morning');
        $this->assertFalse($timeRangeContainer->matches(new DatePoint('2025-06-14 12:30')), 'Saturday after closing');
        $this->assertFalse($timeRangeContainer->matches(new DatePoint('2025-06-15 10:00')), 'Sunday');
    }

    public function testCompanyFleetExampleClosesAtLunchTimeOnWeekdays(): void
    {
        $timeRangeContainer = $this->buildExampleMapConfig('GEOLOC_OBJECTS.example.json', 'company_fleet')->timeRangeContainer;

        $this->assertFalse($timeRangeContainer->matches(new DatePoint('2025-06-09 13:00')), 'Monday at lunch time');
        $this->assertTrue($timeRangeContainer->matches(new DatePoint('2025-06-09 14:30')), 'Monday afternoon');
    }

    public function testPersonalCarExampleOpensAtSixInTheMorning(): void
    {
        $timeRangeContainer = $this->buildExampleMapConfig('GEOLOC_OBJECTS.example.json', 'my_personal_car')->timeRangeContainer;

        $this->assertFalse($timeRangeContainer->matches(new DatePoint('2025-06-09 05:00')));
        $this->assertTrue($timeRangeContainer->matches(new DatePoint('2025-06-09 07:00')));
    }

    public function testDemoSandboxExampleIsAlwaysOpen(): void
    {
        $timeRangeContainer = $this->buildExampleMapConfig('GEOLOC_OBJECTS.example.json', 'demo_sandbox')->timeRangeContainer;

        $this->assertTrue($timeRangeContainer->matches(new DatePoint('2025-06-09 03:00')));
        $this->assertTrue($timeRangeContainer->matches(new DatePoint('2025-06-15 23:00')));
    }

    public function testMyCarExampleAppliesItsWeekdayRange(): void
    {
        $timeRangeContainer = $this->buildExampleMapConfig('geoloc.example.json', 'my_car')->timeRangeContainer;

        $this->assertTrue($timeRangeContainer->matches(new DatePoint('2025-06-10 09:00')), 'Tuesday during the day');
        $this->assertFalse($timeRangeContainer->matches(new DatePoint('2025-06-10 19:00')), 'Tuesday evening');
        $this->assertFalse($timeRangeContainer->matches(new DatePoint('2025-06-14 10:00')), 'Saturday');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function exampleMapProvider(): iterable
    {
        yield 'company_fleet' => ['GEOLOC_OBJECTS.example.json', 'company_fleet'];
        yield 'demo_sandbox' => ['GEOLOC_OBJECTS.example.json', 'demo_sandbox'];
        yield 'my_personal_car' => ['GEOLOC_OBJECTS.example.json', 'my_personal_car'];
        yield 'my_car' => ['geoloc.example.json', 'my_car'];
    }

    #[DataProvider('exampleMapProvider')]
    public function testExampleMapIsBuiltWithoutWarning(string $exampleFileName, string $mapName): void
    {
        $logger = new BufferingLogger();

        $this->buildExampleMapConfig($exampleFileName, $mapName, $logger);

        $this->assertSame([], $logger->cleanLogs());
    }

    public function testTimeRangeWithStartAndEndKeysLogsOneWarning(): void
    {
        $geolocObjects = [
            [
                'mapName' => 'test_map',
                'time_ranges' => [
                    ['days' => ['Monday'], 'start' => '08:00', 'end' => '18:00'],
                ],
                'objects' => [],
            ],
        ];
        $logger = new BufferingLogger();
        $builder = new MapConfigBuilder(new JsonMapConfigurationSource($geolocObjects), $this->httpClient, $this->holidayCalculator, $logger);

        $builder->buildMapConfig('test_map');

        $logs = $logger->cleanLogs();
        $this->assertCount(1, $logs);
        [$level, $message] = $logs[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('start', $message);
    }

    /**
     * @param list<array<string, mixed>> $timeRanges
     * @return array{MapConfigInterface, list<array{string, string}>}
     */
    private function buildMapConfigWithTimeRanges(array $timeRanges): array
    {
        $geolocObjects = [['mapName' => 'test_map', 'time_ranges' => $timeRanges, 'objects' => []]];
        $logger = new BufferingLogger();
        $builder = new MapConfigBuilder(new JsonMapConfigurationSource($geolocObjects), $this->httpClient, $this->holidayCalculator, $logger);

        $mapConfig = $builder->buildMapConfig('test_map');

        $levelsAndMessages = array_map(fn(array $log) => [$log[0], $log[1]], $logger->cleanLogs());

        return [$mapConfig, $levelsAndMessages];
    }

    public function testTimeSlotsWinOverStartTimeAndEndTimeWithOneWarning(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRanges([
            [
                'days' => ['Monday'],
                'startTime' => '00:00',
                'endTime' => '23:59',
                'timeSlots' => [
                    ['startTime' => '08:00', 'endTime' => '12:00'],
                    ['startTime' => '14:00', 'endTime' => '18:00'],
                ],
            ],
        ]);

        $this->assertCount(1, $logs);
        $this->assertSame('warning', $logs[0][0]);
        $this->assertStringContainsString('timeSlots', $logs[0][1]);
        $this->assertTrue($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertFalse($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 13:00')));
        $this->assertTrue($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 15:00')));
    }

    public function testInvalidTimeSlotIsSkippedWithWarningWhileValidSlotApplies(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRanges([
            [
                'days' => ['Monday'],
                'timeSlots' => [
                    ['startTime' => '8:00', 'endTime' => '12:00'],
                    ['startTime' => '14:00', 'endTime' => '18:00'],
                ],
            ],
        ]);

        $this->assertCount(1, $logs);
        $this->assertSame('warning', $logs[0][0]);
        $this->assertFalse($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertTrue($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 15:00')));
    }

    public function testOverlappingTimeSlotIsSkippedWithWarningAndEarlierSlotIsKept(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRanges([
            [
                'days' => ['Monday'],
                'timeSlots' => [
                    ['startTime' => '08:00', 'endTime' => '12:00'],
                    ['startTime' => '12:00', 'endTime' => '14:00'],
                ],
            ],
        ]);

        $this->assertCount(1, $logs);
        $this->assertSame('warning', $logs[0][0]);
        $this->assertTrue($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertFalse($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 13:00')));
    }

    public function testRuleWithOnlyInvalidTimeSlotsIsSkippedSoFollowingRuleDecides(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRanges([
            [
                'days' => ['Monday'],
                'timeSlots' => [['startTime' => 'closed', 'endTime' => '12:00']],
            ],
            [
                'days' => ['Monday'],
                'startTime' => '10:00',
                'endTime' => '11:00',
            ],
        ]);

        $this->assertNotEmpty($logs);
        $this->assertTrue($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 10:30')));
        $this->assertFalse($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 09:00')));
    }

    public function testTimeSlotsThatIsNotAnArraySkipsTheRule(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRanges([
            ['days' => ['Monday'], 'timeSlots' => '08:00-12:00'],
            ['days' => ['Monday'], 'startTime' => '10:00', 'endTime' => '11:00'],
        ]);

        $this->assertNotEmpty($logs);
        $this->assertFalse($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertTrue($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 10:30')));
    }

    public function testRuleWithoutTimeSlotsBehavesAsBeforeWithoutWarning(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRanges([
            ['days' => ['Monday'], 'startTime' => '09:00', 'endTime' => '17:00'],
            ['days' => ['Tuesday'], 'startTime' => 'closed'],
        ]);

        $this->assertSame([], $logs);
        $this->assertTrue($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertTrue($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 17:00')));
        $this->assertFalse($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-05 17:01')));
        $this->assertFalse($mapConfig->timeRangeContainer->matches(new DatePoint('2025-05-06 10:00')));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function definitionChangeProvider(): iterable
    {
        yield 'url' => [['url' => 'https://other.test/position']];
        yield 'query_params' => [['query_params' => ['api_key' => 'abc']]];
        yield 'latitude_json_path' => [['latitude_json_path' => 'data.lat']];
        yield 'longitude_json_path' => [['longitude_json_path' => 'data.lng']];
        yield 'enable_sandbox' => [['enable_sandbox' => true]];
        yield 'name' => [['name' => 'Another vehicle']];
    }

    /**
     * @param array<string, mixed> $objectChange
     */
    #[DataProvider('definitionChangeProvider')]
    public function testChangingTheObjectDefinitionChangesItsFingerprint(array $objectChange): void
    {
        $initialFingerprint = $this->buildFingerprintOfTheOnlyObject($this->buildObjectConfiguration());

        $changedFingerprint = $this->buildFingerprintOfTheOnlyObject([...$this->buildObjectConfiguration(), ...$objectChange]);

        $this->assertNotSame($initialFingerprint, $changedFingerprint);
    }

    public function testRawEntryAndItsNormalizedFormGiveTheSameFingerprint(): void
    {
        $rawObject = $this->buildObjectConfiguration();
        $normalizedObject = [...$rawObject, 'enable_sandbox' => false, 'query_params' => []];

        $this->assertSame(
            $this->buildFingerprintOfTheOnlyObject($rawObject),
            $this->buildFingerprintOfTheOnlyObject($normalizedObject),
        );
    }

    public function testMapNameChangesTheFingerprintOfAnIdenticalObject(): void
    {
        $firstMapFingerprint = $this->buildFingerprintOfTheOnlyObject($this->buildObjectConfiguration(), 'first_map');
        $secondMapFingerprint = $this->buildFingerprintOfTheOnlyObject($this->buildObjectConfiguration(), 'second_map');

        $this->assertNotSame($firstMapFingerprint, $secondMapFingerprint);
    }

    public function testLastKnownPositionMaxAgeIsReadWithoutWarning(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithLastKnownPositionMaxAge(1200);

        $this->assertSame(1200, $mapConfig->lastKnownPositionMaxAge);
        $this->assertSame([], $logs);
    }

    public function testMissingLastKnownPositionMaxAgeIsTheDefaultWithoutWarning(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithLastKnownPositionMaxAge(null);

        $this->assertSame(MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE, $mapConfig->lastKnownPositionMaxAge);
        $this->assertSame([], $logs);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidLastKnownPositionMaxAgeProvider(): iterable
    {
        yield 'negative' => [-1];
        yield 'string' => ['600'];
        yield 'float' => [1.5];
        yield 'above seven days' => [604_801];
    }

    #[DataProvider('invalidLastKnownPositionMaxAgeProvider')]
    public function testInvalidLastKnownPositionMaxAgeIsTheDefaultWithOneWarning(mixed $invalidMaxAge): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithLastKnownPositionMaxAge($invalidMaxAge);

        $this->assertSame(MapConfig::DEFAULT_LAST_KNOWN_POSITION_MAX_AGE, $mapConfig->lastKnownPositionMaxAge);
        $this->assertCount(1, $logs);
        $this->assertSame('warning', $logs[0][0]);
        $this->assertSame(['map_name' => 'test_map'], $logs[0][2]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildObjectConfiguration(): array
    {
        return [
            'name' => 'Vehicle',
            'url' => 'https://example.test/position',
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ];
    }

    /**
     * @param array<string, mixed> $objectConfiguration
     */
    private function buildFingerprintOfTheOnlyObject(array $objectConfiguration, string $mapName = 'test_map'): string
    {
        $builder = new MapConfigBuilder(
            new JsonMapConfigurationSource([['mapName' => $mapName, 'objects' => [$objectConfiguration]]]),
            $this->httpClient,
            $this->holidayCalculator,
            new NullLogger(),
        );

        return $builder->buildMapConfig($mapName)->geolocatableObjects[0]->definitionFingerprint;
    }

    /**
     * @return array{MapConfigInterface, list<array{string, string, array<string, mixed>}>}
     */
    private function buildMapConfigWithLastKnownPositionMaxAge(mixed $maxAge): array
    {
        $mapConfiguration = ['mapName' => 'test_map', 'objects' => []];
        if (null !== $maxAge) {
            $mapConfiguration['last_known_position_max_age'] = $maxAge;
        }

        $logger = new BufferingLogger();
        $builder = new MapConfigBuilder(
            new JsonMapConfigurationSource([$mapConfiguration]),
            $this->httpClient,
            $this->holidayCalculator,
            $logger,
        );

        return [$builder->buildMapConfig('test_map'), array_values($logger->cleanLogs())];
    }

    private function buildExampleMapConfig(string $exampleFileName, string $mapName, LoggerInterface $logger = new NullLogger()): MapConfigInterface
    {
        $exampleFilePath = dirname(__DIR__, 3) . '/' . $exampleFileName;
        $exampleFileContent = file_get_contents($exampleFilePath);
        $this->assertIsString($exampleFileContent);
        $geolocObjects = json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);
        $builder = new MapConfigBuilder(new JsonMapConfigurationSource($geolocObjects), $this->httpClient, $this->holidayCalculator, $logger);

        return $builder->buildMapConfig($mapName);
    }
}
