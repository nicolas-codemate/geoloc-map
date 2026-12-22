<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Model\MapConfig;
use App\Model\PivotMessages;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Tests\Support\MutableMapConfigurationSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\ErrorHandler\BufferingLogger;

class MapConfigBuilderTest extends TestCase
{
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

        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects));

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

        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects));

        $config = $builder->buildMapConfig('test_map');

        $this->assertNull($config->customMessage);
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

        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects));

        $config = $builder->buildMapConfig('test_map');

        $this->assertNull($config->customMessage);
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

        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects));

        $config = $builder->buildMapConfig('test_map');

        // Empty string is a valid custom message (customer might want to show nothing)
        $this->assertSame('', $config->customMessage);
    }

    public function testCompanyFleetExampleAppliesItsWeekdayAndSaturdayRanges(): void
    {
        $timeRuleContainer = $this->buildExampleMapConfig('GEOLOC_OBJECTS.example.json', 'company_fleet')->timeRuleContainer;

        $this->assertFalse($timeRuleContainer->matches(new DatePoint('2025-06-09 07:30')), 'Monday before opening');
        $this->assertTrue($timeRuleContainer->matches(new DatePoint('2025-06-09 09:00')), 'Monday during the day');
        $this->assertFalse($timeRuleContainer->matches(new DatePoint('2025-06-09 18:30')), 'Monday after closing');
        $this->assertTrue($timeRuleContainer->matches(new DatePoint('2025-06-14 10:00')), 'Saturday morning');
        $this->assertFalse($timeRuleContainer->matches(new DatePoint('2025-06-14 12:30')), 'Saturday after closing');
        $this->assertFalse($timeRuleContainer->matches(new DatePoint('2025-06-15 10:00')), 'Sunday');
    }

    public function testCompanyFleetExampleClosesAtLunchTimeOnWeekdays(): void
    {
        $timeRuleContainer = $this->buildExampleMapConfig('GEOLOC_OBJECTS.example.json', 'company_fleet')->timeRuleContainer;

        $this->assertFalse($timeRuleContainer->matches(new DatePoint('2025-06-09 13:00')), 'Monday at lunch time');
        $this->assertTrue($timeRuleContainer->matches(new DatePoint('2025-06-09 14:30')), 'Monday afternoon');
    }

    public function testPersonalCarExampleOpensAtSixInTheMorning(): void
    {
        $timeRuleContainer = $this->buildExampleMapConfig('GEOLOC_OBJECTS.example.json', 'my_personal_car')->timeRuleContainer;

        $this->assertFalse($timeRuleContainer->matches(new DatePoint('2025-06-09 05:00')));
        $this->assertTrue($timeRuleContainer->matches(new DatePoint('2025-06-09 07:00')));
    }

    public function testDemoSandboxExampleIsAlwaysOpen(): void
    {
        $timeRuleContainer = $this->buildExampleMapConfig('GEOLOC_OBJECTS.example.json', 'demo_sandbox')->timeRuleContainer;

        $this->assertTrue($timeRuleContainer->matches(new DatePoint('2025-06-09 03:00')));
        $this->assertTrue($timeRuleContainer->matches(new DatePoint('2025-06-15 23:00')));
    }

    public function testMyCarExampleAppliesItsWeekdayRange(): void
    {
        $timeRuleContainer = $this->buildExampleMapConfig('geoloc.example.json', 'my_car')->timeRuleContainer;

        $this->assertTrue($timeRuleContainer->matches(new DatePoint('2025-06-10 09:00')), 'Tuesday during the day');
        $this->assertFalse($timeRuleContainer->matches(new DatePoint('2025-06-10 19:00')), 'Tuesday evening');
        $this->assertFalse($timeRuleContainer->matches(new DatePoint('2025-06-14 10:00')), 'Saturday');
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

    public function testDefaultCoordinatesAreRoundedToSevenDecimalsWithoutWarning(): void
    {
        $geolocObjects = [
            ['mapName' => 'test_map', 'default_latitude' => 48.123456789, 'default_longitude' => 2.987654321, 'objects' => []],
        ];
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects), logger: $logger);

        $mapConfig = $builder->buildMapConfig('test_map');

        $this->assertSame(48.1234568, $mapConfig->defaultCoordinates->latitude);
        $this->assertSame(2.9876543, $mapConfig->defaultCoordinates->longitude);
        $this->assertSame([], $logger->cleanLogs());
    }

    public function testTimeRuleWithStartAndEndKeysLogsOneWarning(): void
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
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects), logger: $logger);

        $builder->buildMapConfig('test_map');

        $logs = $logger->cleanLogs();
        $this->assertCount(1, $logs);
        [$level, $message] = $logs[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('start', $message);
    }

    public function testTwoBuildsOfTheSameMapLogItsWarningsOnce(): void
    {
        $geolocObjects = [['mapName' => 'test_map', 'refresh_interval' => '5000', 'objects' => []]];
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects), logger: $logger);

        $firstMapConfig = $builder->buildMapConfig('test_map');
        $secondMapConfig = $builder->buildMapConfig('test_map');

        $this->assertCount(1, $logger->cleanLogs());
        $this->assertSame($firstMapConfig->refreshInterval, $secondMapConfig->refreshInterval);
    }

    public function testTwoBuildsOfAMapWithAnInvalidTimeRuleLogItOnce(): void
    {
        $geolocObjects = [['mapName' => 'test_map', 'time_ranges' => [['days' => ['Monday'], 'startTime' => '22:00', 'endTime' => '06:00']], 'objects' => []]];
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects), logger: $logger);

        $builder->buildMapConfig('test_map');
        $builder->buildMapConfig('test_map');

        $this->assertCount(1, $logger->cleanLogs());
    }

    public function testAMapOfASourceThatCanChangeIsReadAtEachBuildAndItsWarningsAreLoggedOnce(): void
    {
        $mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
        $mutableSource->replaceMapConfigurations([['mapName' => 'test_map', 'refresh_interval' => '5000', 'objects' => []]]);
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build($mutableSource, logger: $logger);
        $builder->buildMapConfig('test_map');
        $this->assertCount(1, $logger->cleanLogs());

        $builder->buildMapConfig('test_map');
        $this->assertCount(0, $logger->cleanLogs());

        $mutableSource->replaceMapConfigurations([['mapName' => 'test_map', 'refresh_interval' => 6000, 'objects' => []]]);
        $changedMapConfig = $builder->buildMapConfig('test_map');

        $this->assertSame(6000, $changedMapConfig->refreshInterval);
        $this->assertCount(0, $logger->cleanLogs());
    }

    public function testAChangedMapOfASourceThatCanChangeLogsOnlyItsNewWarning(): void
    {
        $mapWithAFaultyInterval = ['mapName' => 'test_map', 'refresh_interval' => '5000', 'default_zoom_level' => 10, 'objects' => []];
        $mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
        $mutableSource->replaceMapConfigurations([$mapWithAFaultyInterval]);
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build($mutableSource, logger: $logger);
        $builder->buildMapConfig('test_map');
        $this->assertCount(1, $logger->cleanLogs());

        $mutableSource->replaceMapConfigurations([[...$mapWithAFaultyInterval, 'default_zoom_level' => 11]]);
        $this->assertSame(11, $builder->buildMapConfig('test_map')->defaultZoomLevel);
        $this->assertCount(0, $logger->cleanLogs());

        $mutableSource->replaceMapConfigurations([[...$mapWithAFaultyInterval, 'default_latitude' => '48.8575']]);
        $builder->buildMapConfig('test_map');
        $logs = array_values($logger->cleanLogs());
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('default_latitude', $logs[0][1]);
    }

    public function testTwoMapsWithTheSameFaultEachLogTheirWarning(): void
    {
        $mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
        $mutableSource->replaceMapConfigurations([
            ['mapName' => 'first_map', 'refresh_interval' => '5000', 'objects' => []],
            ['mapName' => 'second_map', 'refresh_interval' => '5000', 'objects' => []],
        ]);
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build($mutableSource, logger: $logger);

        $builder->buildMapConfig('first_map');
        $builder->buildMapConfig('second_map');
        $builder->buildMapConfig('first_map');
        $builder->buildMapConfig('second_map');

        $this->assertSame(['first_map', 'second_map'], array_map(static fn(array $log): string => $log[2]['map_name'], array_values($logger->cleanLogs())));
    }

    public function testARuleThatCannotBeBuiltIsLoggedOnceWhateverReadsIt(): void
    {
        $timeRules = [['days' => ['Monday'], 'startTime' => '22:00', 'endTime' => '06:00']];
        $mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
        $mutableSource->replaceMapConfigurations([['mapName' => 'test_map', 'time_ranges' => $timeRules, 'objects' => []]]);
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build($mutableSource, logger: $logger);

        $builder->buildMapConfig('test_map');
        $builder->buildMapConfig('test_map');
        $builder->buildTimeRuleContainer($timeRules, 'test_map');

        $this->assertCount(1, $logger->cleanLogs());
    }

    public function testAKeptValueIsSaidToBeCorrectedInTheAdministrationOnlyForASourceThatCanChange(): void
    {
        $geolocObjects = [['mapName' => 'test_map', 'refresh_interval' => 1500, 'objects' => []]];
        $mutableSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([]));
        $mutableSource->replaceMapConfigurations($geolocObjects);
        $storedMapLogger = new BufferingLogger();
        $jsonModeLogger = new BufferingLogger();

        MapConfigBuilderFactory::build($mutableSource, logger: $storedMapLogger)->buildMapConfig('test_map');
        MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects), logger: $jsonModeLogger)->buildMapConfig('test_map');

        $storedMapLogs = $storedMapLogger->cleanLogs();
        $jsonModeLogs = $jsonModeLogger->cleanLogs();
        $this->assertCount(1, $storedMapLogs);
        $this->assertStringEndsWith(PivotMessages::VALUE_KEPT_AS_STORED_MESSAGE, $storedMapLogs[0][1]);
        $this->assertCount(1, $jsonModeLogs);
        $this->assertStringEndsWith(PivotMessages::VALUE_KEPT_IN_JSON_MODE_MESSAGE, $jsonModeLogs[0][1]);
    }

    /**
     * @param list<array<string, mixed>> $timeRules
     * @return array{MapConfig, list<array{string, string}>}
     */
    private function buildMapConfigWithTimeRules(array $timeRules): array
    {
        $geolocObjects = [['mapName' => 'test_map', 'time_ranges' => $timeRules, 'objects' => []]];
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects), logger: $logger);

        $mapConfig = $builder->buildMapConfig('test_map');

        $levelsAndMessages = array_map(fn(array $log) => [$log[0], $log[1]], $logger->cleanLogs());

        return [$mapConfig, $levelsAndMessages];
    }

    public function testTimeSlotsWinOverStartTimeAndEndTimeWithOneWarning(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRules([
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
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertFalse($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 13:00')));
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 15:00')));
    }

    public function testInvalidTimeSlotIsSkippedWithWarningWhileValidSlotApplies(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRules([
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
        $this->assertFalse($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 15:00')));
    }

    public function testOverlappingTimeSlotIsSkippedWithWarningAndEarlierSlotIsKept(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRules([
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
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertFalse($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 13:00')));
    }

    public function testRuleWithOnlyInvalidTimeSlotsIsSkippedSoFollowingRuleDecides(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRules([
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
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 10:30')));
        $this->assertFalse($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 09:00')));
    }

    public function testTimeSlotsThatIsNotAnArraySkipsTheRule(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRules([
            ['days' => ['Monday'], 'timeSlots' => '08:00-12:00'],
            ['days' => ['Monday'], 'startTime' => '10:00', 'endTime' => '11:00'],
        ]);

        $this->assertNotEmpty($logs);
        $this->assertFalse($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 10:30')));
    }

    public function testRuleWithoutTimeSlotsBehavesAsBeforeWithoutWarning(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRules([
            ['days' => ['Monday'], 'startTime' => '09:00', 'endTime' => '17:00'],
            ['days' => ['Tuesday'], 'startTime' => 'closed'],
        ]);

        $this->assertSame([], $logs);
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 09:00')));
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 17:00')));
        $this->assertFalse($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 17:01')));
        $this->assertFalse($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-06 10:00')));
    }

    public function testTimeRuleWithAnUnknownKeyLogsOneWarningCitingTheKeyAndTheMap(): void
    {
        [$mapConfig, $logs] = $this->buildMapConfigWithTimeRules([
            ['days' => ['Monday'], 'start_time' => '08:00', 'endTime' => '18:00'],
        ]);

        $this->assertCount(1, $logs);
        $this->assertSame('warning', $logs[0][0]);
        $this->assertStringContainsString('Map "test_map": configuration warning: Carte « test_map », time_ranges[0]', $logs[0][1]);
        $this->assertStringContainsString('start_time', $logs[0][1]);
        $this->assertTrue($mapConfig->timeRuleContainer->matches(new DatePoint('2025-05-05 12:00')));
    }

    public function testValuesOfAWrongTypeGiveTheDefaultsWithOneWarningEach(): void
    {
        $geolocObjects = [
            [
                'mapName' => 'test_map',
                'default_latitude' => '48.8575',
                'refresh_interval' => '5000',
                'time_ranges' => [],
                'objects' => [
                    ['name' => 42, 'url' => 'https://example.test/position', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
                ],
            ],
        ];
        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects), logger: $logger);

        $mapConfig = $builder->buildMapConfig('test_map');

        $this->assertSame(5000, $mapConfig->refreshInterval);
        $this->assertSame(0.0, $mapConfig->defaultCoordinates->latitude);
        $this->assertSame([], $mapConfig->geolocatedObjects);
        $logs = array_values($logger->cleanLogs());
        $this->assertCount(3, $logs);
        $this->assertStringStartsWith('Map "test_map": configuration warning: Carte « test_map », default_latitude : ', $logs[0][1]);
        $this->assertStringStartsWith('Map "test_map": configuration warning: Carte « test_map », refresh_interval : ', $logs[1][1]);
        $this->assertStringStartsWith('Map "test_map": configuration warning: Carte « test_map », objects[0].name : ', $logs[2][1]);
        foreach ($logs as $log) {
            $this->assertSame('warning', $log[0]);
            $this->assertSame(['map_name' => 'test_map'], $log[2]);
        }
    }

    public function testNoContentOfTheMapCanRaiseAnError(): void
    {
        $geolocObjects = [
            [
                'mapName' => 'test_map',
                'default_latitude' => ['a'],
                'default_longitude' => true,
                'default_zoom_level' => 99,
                'refresh_interval' => null,
                'last_known_position_max_age' => 'soon',
                'custom_message' => 12,
                'time_ranges' => [null, 12, ['days' => 'Monday'], ['days' => [3], 'timeSlots' => [null, 'x']]],
                'objects' => [null, 12, ['name' => ['x']], ['name' => 'a', 'query_params' => 'x', 'enable_sandbox' => []]],
            ],
        ];
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects));

        $mapConfig = $builder->buildMapConfig('test_map');

        $this->assertSame(12, $mapConfig->defaultZoomLevel);
        $this->assertNull($mapConfig->customMessage);
        $this->assertSame([], $mapConfig->geolocatedObjects);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function legacyBoundsNotInHoursAndMinutesProvider(): iterable
    {
        yield 'end 24:00 never closes within the day' => ['08:00', '24:00', ['08:00']];
        yield 'end 18h00 closes once every 18:xx minute has passed' => ['08:00', '18h00', ['08:00', '19:00']];
        yield 'bounds with seconds flip one minute late' => ['08:00:00', '18:00:00', ['08:01', '18:01']];
    }

    /**
     * @param list<string> $expectedStateChangeTimes
     */
    #[DataProvider('legacyBoundsNotInHoursAndMinutesProvider')]
    public function testLegacyBoundsNotInHoursAndMinutesOpenTheMinutesTheyAlwaysOpened(
        string $startTime,
        string $endTime,
        array $expectedStateChangeTimes,
    ): void {
        $builder = $this->buildBuilderLoggingTo(new NullLogger());

        $timeRules = $builder->buildTimeRuleContainer([['days' => ['Monday'], 'startTime' => $startTime, 'endTime' => $endTime]], 'test_map')->getTimeRules();

        $this->assertSame($expectedStateChangeTimes, $timeRules[0]->getStateChangeTimesOfDay());
        foreach ($expectedStateChangeTimes as $stateChangeTime) {
            $minuteBefore = new DatePoint('2025-06-16 ' . $stateChangeTime)->modify('-1 minute');
            $this->assertNotSame($timeRules[0]->isOpen($minuteBefore), $timeRules[0]->isOpen(new DatePoint('2025-06-16 ' . $stateChangeTime)));
        }
    }

    public function testLegacyBoundsNotInHoursAndMinutesLogOneWarningWithTheSlotApplied(): void
    {
        $logger = new BufferingLogger();

        $this->buildBuilderLoggingTo($logger)->buildTimeRuleContainer([['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '24:00']], 'test_map');

        $logs = array_values($logger->cleanLogs());
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('Map "test_map": configuration warning: Carte « test_map », time_ranges[0]', $logs[0][1]);
        $this->assertStringContainsString('de 08:00 à 23:59', $logs[0][1]);
    }

    public function testLegacyOvernightSlotIsAClosedRuleWithOneWarning(): void
    {
        $logger = new BufferingLogger();

        $timeRules = $this->buildBuilderLoggingTo($logger)->buildTimeRuleContainer([['days' => ['Monday'], 'startTime' => '22:00', 'endTime' => '06:00']], 'test_map')->getTimeRules();

        $this->assertSame([], $timeRules[0]->getStateChangeTimesOfDay());
        $this->assertFalse($timeRules[0]->isOpen(new DatePoint('2025-06-16 23:00')));
        $this->assertFalse($timeRules[0]->isOpen(new DatePoint('2025-06-16 03:00')));
        $this->assertCount(1, $logger->cleanLogs());
    }

    public function testLegacySlotOfOneMinuteIsAClosedRuleWithOneWarning(): void
    {
        $logger = new BufferingLogger();

        $timeRules = $this->buildBuilderLoggingTo($logger)->buildTimeRuleContainer([['days' => ['Monday'], 'startTime' => '12:00', 'endTime' => '12:00']], 'test_map')->getTimeRules();

        $this->assertSame([], $timeRules[0]->getStateChangeTimesOfDay());
        $this->assertFalse($timeRules[0]->isOpen(new DatePoint('2025-06-16 15:00')));
        $logs = array_values($logger->cleanLogs());
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('comme une règle « closed »', $logs[0][1]);
    }

    public function testDroppedRuleLeavesAHoleInTheIndexesOfTheTimeRules(): void
    {
        $timeRules = $this->buildBuilderLoggingTo(new NullLogger())->buildTimeRuleContainer([
            ['days' => ['Mondy'], 'startTime' => 'closed'],
            ['days' => ['Tuesday'], 'startTime' => 'open'],
        ], 'test_map')->getTimeRules();

        $this->assertSame([1], array_keys($timeRules));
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
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource([['mapName' => $mapName, 'objects' => [$objectConfiguration]]]));

        return $builder->buildMapConfig($mapName)->geolocatedObjects[0]->definitionFingerprint;
    }

    /**
     * @return array{MapConfig, list<array{string, string, array<string, mixed>}>}
     */
    private function buildMapConfigWithLastKnownPositionMaxAge(mixed $maxAge): array
    {
        $mapConfiguration = ['mapName' => 'test_map', 'objects' => []];
        if (null !== $maxAge) {
            $mapConfiguration['last_known_position_max_age'] = $maxAge;
        }

        $logger = new BufferingLogger();
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource([$mapConfiguration]), logger: $logger);

        return [$builder->buildMapConfig('test_map'), array_values($logger->cleanLogs())];
    }

    private function buildBuilderLoggingTo(LoggerInterface $logger): MapConfigBuilder
    {
        return MapConfigBuilderFactory::build(new JsonMapConfigurationSource([]), logger: $logger);
    }

    private function buildExampleMapConfig(string $exampleFileName, string $mapName, LoggerInterface $logger = new NullLogger()): MapConfig
    {
        $exampleFilePath = dirname(__DIR__, 3) . '/' . $exampleFileName;
        $exampleFileContent = file_get_contents($exampleFilePath);
        $this->assertIsString($exampleFileContent);
        $geolocObjects = json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($geolocObjects), logger: $logger);

        return $builder->buildMapConfig($mapName);
    }
}
