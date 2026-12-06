<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\PivotMapConfigurationValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PivotMapConfigurationValidatorTest extends TestCase
{
    private PivotMapConfigurationValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new PivotMapConfigurationValidator();
    }

    /**
     * @param array<string, mixed> $overriddenKeys
     * @return array<string, mixed>
     */
    private static function validMapConfiguration(array $overriddenKeys = []): array
    {
        return [
            'mapName' => 'my_car',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'time_ranges' => [
                ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00'],
            ],
            'objects' => [
                ['name' => 'My Vehicle', 'url' => 'https://example.com/api', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
            ...$overriddenKeys,
        ];
    }

    /**
     * @param array<string, mixed> $timeRange
     * @return array<string, mixed>
     */
    private static function mapConfigurationWithTimeRange(array $timeRange): array
    {
        return self::validMapConfiguration(['time_ranges' => [$timeRange]]);
    }

    /**
     * @param array<mixed> $object
     * @return array<string, mixed>
     */
    private static function mapConfigurationWithObject(array $object): array
    {
        return self::validMapConfiguration(['objects' => [$object]]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedMapConfigurationProvider(): iterable
    {
        yield 'invalid day' => [
            self::mapConfigurationWithTimeRange(['days' => ['Mondy'], 'startTime' => '08:00', 'endTime' => '18:00']),
            'Map "my_car", time range 0: Invalid day format: \'Mondy\'',
        ];
        yield 'days that is not a list' => [
            self::mapConfigurationWithTimeRange(['days' => 'Monday']),
            'Map "my_car", time range 0: "days" must be a list',
        ];
        yield 'day that is not a string' => [
            self::mapConfigurationWithTimeRange(['days' => ['Monday', 1]]),
            'Map "my_car", time range 0: day 1 must be a string',
        ];
        yield 'timeSlots that is not a list' => [
            self::mapConfigurationWithTimeRange(['days' => ['Monday'], 'timeSlots' => '08:00-12:00']),
            'Map "my_car", time range 0: "timeSlots" must be a list',
        ];
        yield 'time slot without string bounds' => [
            self::mapConfigurationWithTimeRange(['days' => ['Monday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => 12]]]),
            'Map "my_car", time range 0: time slot 0 needs string "startTime" and "endTime"',
        ];
        yield 'time slot with an invalid time' => [
            self::mapConfigurationWithTimeRange(['days' => ['Monday'], 'timeSlots' => [['startTime' => '8:00', 'endTime' => '12:00']]]),
            'Map "my_car", time range 0: Invalid time "8:00"',
        ];
        yield 'overlapping time slots' => [
            self::mapConfigurationWithTimeRange(['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00'],
                ['startTime' => '12:00', 'endTime' => '14:00'],
            ]]),
            'Map "my_car", time range 0: Time slots "08:00 - 12:00" and "12:00 - 14:00" overlap',
        ];
        yield 'empty timeSlots' => [
            self::mapConfigurationWithTimeRange(['days' => ['Monday'], 'timeSlots' => []]),
            'Map "my_car", time range 0: A time range needs at least one time slot',
        ];
        yield 'legacy bound that is not a string' => [
            self::mapConfigurationWithTimeRange(['days' => ['Monday'], 'startTime' => 8]),
            'Map "my_car", time range 0: "startTime" must be a string',
        ];
        yield 'latitude given as a string' => [
            self::validMapConfiguration(['default_latitude' => '48.8']),
            'Map "my_car": "default_latitude" must be a number',
        ];
        yield 'latitude too large for a double' => [
            self::validMapConfiguration(['default_latitude' => INF]),
            'Map "my_car": "default_latitude" must be a finite number',
        ];
        yield 'longitude too large for a double' => [
            self::validMapConfiguration(['default_longitude' => -INF]),
            'Map "my_car": "default_longitude" must be a finite number',
        ];
        yield 'zoom level too large for a double' => [
            self::validMapConfiguration(['default_zoom_level' => INF]),
            'Map "my_car": "default_zoom_level" must be an integer',
        ];
        yield 'refresh interval too large for a double' => [
            self::validMapConfiguration(['refresh_interval' => INF]),
            'Map "my_car": "refresh_interval" must be an integer',
        ];
        yield 'zoom level with decimals' => [
            self::validMapConfiguration(['default_zoom_level' => 12.5]),
            'Map "my_car": "default_zoom_level" must be an integer',
        ];
        yield 'refresh interval given as a string' => [
            self::validMapConfiguration(['refresh_interval' => '5000']),
            'Map "my_car": "refresh_interval" must be an integer',
        ];
        yield 'objects that is not a list' => [
            self::validMapConfiguration(['objects' => 'none']),
            'Map "my_car": "objects" must be a list',
        ];
        yield 'object name that is not a string' => [
            self::mapConfigurationWithObject(['name' => 42]),
            'Map "my_car", object 0: "name" must be a string',
        ];
        yield 'object url that is not a string' => [
            self::mapConfigurationWithObject(['name' => 'My Vehicle', 'url' => ['https://example.com']]),
            'Map "my_car", object 0: "url" must be a string',
        ];
        yield 'object json path that is not a string' => [
            self::mapConfigurationWithObject(['name' => 'My Vehicle', 'latitude_json_path' => 779]),
            'Map "my_car", object 0: "latitude_json_path" must be a string',
        ];
        yield 'query_params that is not an object' => [
            self::mapConfigurationWithObject(['name' => 'My Vehicle', 'query_params' => 'device_id=1']),
            'Map "my_car", object 0: "query_params" must be an object',
        ];
        yield 'query parameter too large for a double' => [
            self::mapConfigurationWithObject(['name' => 'My Vehicle', 'query_params' => ['radius' => INF]]),
            'Map "my_car", object 0: "query_params" must hold finite numbers only',
        ];
        yield 'non-finite number nested deep in query_params' => [
            self::mapConfigurationWithObject(['name' => 'My Vehicle', 'query_params' => ['filter' => ['area' => [1.5, NAN]]]]),
            'Map "my_car", object 0: "query_params" must hold finite numbers only',
        ];
    }

    /**
     * @param array<string, mixed> $mapConfiguration
     */
    #[DataProvider('refusedMapConfigurationProvider')]
    public function testValueTheJsonModeCrashesOnOrRejectsIsAnError(array $mapConfiguration, string $expectedErrorStart): void
    {
        $result = $this->validator->validate([$mapConfiguration]);

        $this->assertCount(1, $result->errors);
        $this->assertStringStartsWith($expectedErrorStart, $result->errors[0]);
        $this->assertSame([], $result->warnings);
        $this->assertSame([], $result->acceptedMapConfigurations);
    }

    public function testEveryErrorOfEveryMapIsCollectedInOneCall(): void
    {
        $result = $this->validator->validate([
            self::validMapConfiguration([
                'default_zoom_level' => 12.5,
                'time_ranges' => [['days' => ['Mondy', 'Tuesday', 'Wensday']]],
            ]),
            self::validMapConfiguration([
                'mapName' => 'company_fleet',
                'objects' => [['name' => 'Vehicle 1'], ['name' => 2]],
            ]),
            self::validMapConfiguration(['mapName' => 'demo_sandbox']),
        ]);

        $this->assertCount(4, $result->errors);
        $this->assertStringStartsWith('Map "my_car": "default_zoom_level"', $result->errors[0]);
        $this->assertStringContainsString('\'Mondy\'', $result->errors[1]);
        $this->assertStringContainsString('\'Wensday\'', $result->errors[2]);
        $this->assertStringStartsWith('Map "company_fleet", object 1: "name"', $result->errors[3]);
        $this->assertSame(['demo_sandbox'], array_column($result->acceptedMapConfigurations, 'mapName'));
    }

    /**
     * @return iterable<string, array{list<mixed>, string, list<string>}>
     */
    public static function skippedOrIgnoredValueProvider(): iterable
    {
        yield 'map that is not an object' => [
            ['not a map', self::validMapConfiguration()],
            'Map at index 0 is not an object, skipped',
            ['my_car'],
        ];
        yield 'map without mapName' => [
            [self::validMapConfiguration(['mapName' => null]), self::validMapConfiguration(['mapName' => 'demo_sandbox'])],
            'Map at index 0 has no "mapName" string, skipped',
            ['demo_sandbox'],
        ];
        yield 'map with an empty mapName' => [
            [self::validMapConfiguration(['mapName' => ''])],
            'Map at index 0 has no "mapName" string, skipped',
            [],
        ];
        yield 'map with a mapName already used' => [
            [self::validMapConfiguration(), self::validMapConfiguration(['default_zoom_level' => 12.5])],
            'Map at index 1: "mapName" "my_car" is already used by an earlier map, skipped',
            ['my_car'],
        ];
        yield 'custom_message that is not a string' => [
            [self::validMapConfiguration(['custom_message' => ['Véhicule non disponible']])],
            'Map "my_car": "custom_message" is not a string, ignored',
            ['my_car'],
        ];
        yield 'time_ranges that is not a list' => [
            [self::validMapConfiguration(['time_ranges' => 'always'])],
            'Map "my_car": "time_ranges" is not a list, ignored',
            ['my_car'],
        ];
        yield 'time range that is not an object' => [
            [self::validMapConfiguration(['time_ranges' => ['Monday']])],
            'Map "my_car", time range 0 is not an object, skipped',
            ['my_car'],
        ];
        yield 'time range without day' => [
            [self::mapConfigurationWithTimeRange(['startTime' => '08:00', 'endTime' => '18:00'])],
            'Map "my_car", time range 0 has no day, skipped',
            ['my_car'],
        ];
        yield 'time range with an empty days list' => [
            [self::mapConfigurationWithTimeRange(['days' => [], 'startTime' => '25:00'])],
            'Map "my_car", time range 0 has no day, skipped',
            ['my_car'],
        ];
        yield 'time range with start and end keys' => [
            [self::mapConfigurationWithTimeRange(['days' => ['Monday'], 'start' => '08:00', 'end' => '18:00'])],
            'Map "my_car", time range 0 uses "start"/"end" keys, which are ignored',
            ['my_car'],
        ];
        yield 'time range with timeSlots and startTime' => [
            [self::mapConfigurationWithTimeRange([
                'days' => ['Monday'],
                'startTime' => 'closed',
                'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00']],
            ])],
            'Map "my_car", time range 0 has both "timeSlots" and "startTime"/"endTime"; "timeSlots" is used',
            ['my_car'],
        ];
        yield 'object that is not an object' => [
            [self::validMapConfiguration(['objects' => ['My Vehicle']])],
            'Map "my_car", object 0 is not an object, kept with default values',
            ['my_car'],
        ];
        yield 'enable_sandbox that is not a boolean' => [
            [self::mapConfigurationWithObject(['name' => 'Demo', 'enable_sandbox' => 'yes'])],
            'Map "my_car", object 0: "enable_sandbox" is not a boolean, read as true',
            ['my_car'],
        ];
    }

    /**
     * @param list<mixed>  $pivotMapConfigurations
     * @param list<string> $expectedAcceptedMapNames
     */
    #[DataProvider('skippedOrIgnoredValueProvider')]
    public function testValueTheJsonModeSkipsOrIgnoresIsAWarning(
        array $pivotMapConfigurations,
        string $expectedWarningStart,
        array $expectedAcceptedMapNames,
    ): void {
        $result = $this->validator->validate($pivotMapConfigurations);

        $this->assertSame([], $result->errors);
        $this->assertCount(1, $result->warnings);
        $this->assertStringStartsWith($expectedWarningStart, $result->warnings[0]);
        $this->assertSame($expectedAcceptedMapNames, array_column($result->acceptedMapConfigurations, 'mapName'));
    }

    public function testFirstMapWithADuplicatedNameIsTheOneAccepted(): void
    {
        $firstMapConfiguration = self::validMapConfiguration(['default_zoom_level' => 10]);
        $result = $this->validator->validate([$firstMapConfiguration, self::validMapConfiguration(['default_zoom_level' => 15])]);

        $this->assertSame([$firstMapConfiguration], $result->acceptedMapConfigurations);
    }

    public function testOvernightLegacyTimeRangeIsAcceptedAsInJsonMode(): void
    {
        $mapConfiguration = self::mapConfigurationWithTimeRange(['days' => ['Friday'], 'startTime' => '22:00', 'endTime' => '06:00']);

        $result = $this->validator->validate([$mapConfiguration]);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame([$mapConfiguration], $result->acceptedMapConfigurations);
    }

    public function testMissingOrNullOptionalValuesAreNeitherErrorsNorWarnings(): void
    {
        $result = $this->validator->validate([
            ['mapName' => 'bare_map'],
            [
                'mapName' => 'null_values_map',
                'default_latitude' => null,
                'default_zoom_level' => null,
                'custom_message' => null,
                'time_ranges' => [['days' => ['Monday'], 'startTime' => null, 'endTime' => null]],
                'objects' => [['name' => null, 'url' => null, 'query_params' => null, 'enable_sandbox' => null]],
            ],
        ]);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame(['bare_map', 'null_values_map'], array_column($result->acceptedMapConfigurations, 'mapName'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exampleFileProvider(): iterable
    {
        yield 'test fixture' => ['tests/Fixtures/geoloc_test.json'];
        yield 'geoloc.example.json' => ['geoloc.example.json'];
        yield 'GEOLOC_OBJECTS.example.json' => ['GEOLOC_OBJECTS.example.json'];
    }

    #[DataProvider('exampleFileProvider')]
    public function testExampleFileIsAcceptedWithoutErrorNorWarning(string $exampleFileRelativePath): void
    {
        $exampleFileContent = file_get_contents(dirname(__DIR__, 3) . '/' . $exampleFileRelativePath);
        $this->assertIsString($exampleFileContent);
        $pivotMapConfigurations = json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);

        $result = $this->validator->validate($pivotMapConfigurations);

        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->warnings);
        $this->assertSame($pivotMapConfigurations, $result->acceptedMapConfigurations);
    }
}
