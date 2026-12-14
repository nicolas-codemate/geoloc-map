<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Model\MapConfigInterface;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapDefinitionConverter;
use App\Service\PivotMapConfigurationValidator;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Tests\Support\PivotMapConfigurationCompleter;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class MapDefinitionConverterTest extends TestCase
{
    private MapDefinitionConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new MapDefinitionConverter();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function timeRuleShapeProvider(): iterable
    {
        yield 'legacy rule with one slot' => [
            ['days' => ['Monday', 'Tuesday'], 'startTime' => '08:00', 'endTime' => '18:00'],
            ['days' => ['Monday', 'Tuesday'], 'startTime' => '08:00', 'endTime' => '18:00'],
        ];
        yield 'overnight legacy rule' => [
            ['days' => ['Friday'], 'startTime' => '22:00', 'endTime' => '06:00'],
            ['days' => ['Friday'], 'startTime' => '22:00', 'endTime' => '06:00'],
        ];
        yield 'open all day' => [
            ['days' => ['bastille_day'], 'startTime' => 'open'],
            ['days' => ['bastille_day'], 'startTime' => 'open'],
        ];
        yield 'closed all day' => [
            ['days' => ['french_holidays'], 'startTime' => 'closed'],
            ['days' => ['french_holidays'], 'startTime' => 'closed'],
        ];
        yield 'timeSlots with one slot' => [
            ['days' => ['Saturday'], 'timeSlots' => [['startTime' => '09:00', 'endTime' => '12:00']]],
            ['days' => ['Saturday'], 'startTime' => '09:00', 'endTime' => '12:00'],
        ];
        yield 'timeSlots with two slots' => [
            ['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00'],
                ['startTime' => '14:00', 'endTime' => '18:00'],
            ]],
            ['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00'],
                ['startTime' => '14:00', 'endTime' => '18:00'],
            ]],
        ];
        yield 'timeSlots next to startTime and endTime' => [
            ['days' => ['Monday'], 'startTime' => 'closed', 'endTime' => '23:59', 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00'],
                ['startTime' => '14:00', 'endTime' => '18:00'],
            ]],
            ['days' => ['Monday'], 'timeSlots' => [
                ['startTime' => '08:00', 'endTime' => '12:00'],
                ['startTime' => '14:00', 'endTime' => '18:00'],
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $pivotTimeRule
     * @param array<string, mixed> $expectedExportedTimeRule
     */
    #[DataProvider('timeRuleShapeProvider')]
    public function testTimeRuleIsExportedInItsCanonicalShapeAndServedTheSame(array $pivotTimeRule, array $expectedExportedTimeRule): void
    {
        $pivotMapConfiguration = [
            'mapName' => 'my_car',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 5000,
            'time_ranges' => [$pivotTimeRule],
            'objects' => [],
        ];

        $exportedMapConfiguration = $this->exportThroughMapDefinition($pivotMapConfiguration);

        $this->assertSame([$expectedExportedTimeRule], $exportedMapConfiguration['time_ranges']);
        $this->assertMapIsServedTheSameAndExportIsStable($pivotMapConfiguration, $exportedMapConfiguration);
    }

    public function testExportKeepsPresentKeysInOrderAndLeavesAbsentOptionalKeysOut(): void
    {
        $pivotMapConfiguration = [
            'mapName' => 'company_fleet',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 10000,
            'objects' => [
                [
                    'name' => 'Vehicle 2 - Jeedom Integration',
                    'url' => 'https://jeedom.example.com/core/api/jeeApi.php',
                    'query_params' => ['plugin' => 'jMQTT', 'apikey' => 'jeedom-api-key', 'id' => '[779,780]'],
                    'latitude_json_path' => '779',
                    'longitude_json_path' => '780',
                ],
                ['name' => 'Demo Vehicle (Sandbox)', 'enable_sandbox' => true],
            ],
        ];

        $exportedMapConfiguration = $this->exportThroughMapDefinition($pivotMapConfiguration);

        $this->assertSame([
            'mapName' => 'company_fleet',
            'default_latitude' => 48.8575,
            'default_longitude' => 2.3514,
            'default_zoom_level' => 12,
            'refresh_interval' => 10000,
            'last_known_position_max_age' => 600,
            'time_ranges' => [],
            'objects' => [
                [
                    'name' => 'Vehicle 2 - Jeedom Integration',
                    'url' => 'https://jeedom.example.com/core/api/jeeApi.php',
                    'query_params' => ['plugin' => 'jMQTT', 'apikey' => 'jeedom-api-key', 'id' => '[779,780]'],
                    'latitude_json_path' => '779',
                    'longitude_json_path' => '780',
                    'enable_sandbox' => false,
                ],
                ['name' => 'Demo Vehicle (Sandbox)', 'enable_sandbox' => true],
            ],
        ], $exportedMapConfiguration);
        $this->assertMapIsServedTheSameAndExportIsStable($pivotMapConfiguration, $exportedMapConfiguration);
    }

    public function testRuleWithoutBoundsAcceptedByTheValidatorIsStoredWithTheDefaultSlotAndServedTheSame(): void
    {
        $pivotMapConfiguration = [
            'mapName' => 'my_car',
            'time_ranges' => [
                ['days' => ['Sunday']],
                ['days' => ['Saturday'], 'startTime' => '10:00'],
            ],
            'objects' => [],
        ];
        $validationResult = new PivotMapConfigurationValidator(Validation::createValidator())->validate([$pivotMapConfiguration]);
        $this->assertSame([], $validationResult->errors);

        $mapDefinition = $this->converter->toMapDefinition($validationResult->normalizedMapConfigurations[0], new DateTimeImmutable('2026-12-06 10:00:00'));
        $exportedMapConfiguration = $this->converter->toPivot($mapDefinition, $mapDefinition->getGeolocatedObjects()->getValues());

        $this->assertSame([
            ['days' => ['Sunday'], 'startTime' => '00:00', 'endTime' => '23:59'],
            ['days' => ['Saturday'], 'startTime' => '10:00', 'endTime' => '23:59'],
        ], $exportedMapConfiguration['time_ranges']);
        $this->assertMapIsServedTheSameAndExportIsStable($pivotMapConfiguration, $exportedMapConfiguration);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mapKeyAddedByTheValidatorProvider(): iterable
    {
        yield 'mapName' => ['mapName'];
        yield 'default_latitude' => ['default_latitude'];
        yield 'default_longitude' => ['default_longitude'];
        yield 'default_zoom_level' => ['default_zoom_level'];
        yield 'refresh_interval' => ['refresh_interval'];
        yield 'last_known_position_max_age' => ['last_known_position_max_age'];
        yield 'objects' => ['objects'];
    }

    #[DataProvider('mapKeyAddedByTheValidatorProvider')]
    public function testMapWithoutAKeyTheValidatorAlwaysGivesIsRefused(string $missingMapKey): void
    {
        $pivotMapConfiguration = PivotMapConfigurationCompleter::completeMapForStorage(['mapName' => 'my_car']);
        unset($pivotMapConfiguration[$missingMapKey]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf('holds "%s"', $missingMapKey));

        $this->exportThroughMapDefinitionAsGiven($pivotMapConfiguration);
    }

    public function testCustomMessageThatIsNotAStringIsRefused(): void
    {
        $this->expectException(LogicException::class);

        $this->exportThroughMapDefinition(['mapName' => 'bare_map', 'custom_message' => ['not', 'a', 'string']]);
    }

    public function testTimeRulesThatIsNotAListIsRefused(): void
    {
        $this->expectException(LogicException::class);

        $this->exportThroughMapDefinition(['mapName' => 'my_car', 'time_ranges' => 'always']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function timeRuleTheValidatorRefusesProvider(): iterable
    {
        yield 'rule that is not an object' => ['not a rule'];
        yield 'rule without days' => [['startTime' => '08:00']];
        yield 'rule with an empty day list' => [['days' => [], 'startTime' => '08:00']];
        yield 'rule without time keys' => [['days' => ['Sunday']]];
        yield 'rule with the legacy start and end keys only' => [['days' => ['Monday'], 'start' => '08:00', 'end' => '18:00']];
        yield 'rule with only a start time' => [['days' => ['Sunday'], 'startTime' => '10:00']];
        yield 'rule with an empty time slot list' => [['days' => ['Monday'], 'timeSlots' => []]];
        yield 'time slot without an end time' => [['days' => ['Monday'], 'timeSlots' => [['startTime' => '08:00']]]];
    }

    #[DataProvider('timeRuleTheValidatorRefusesProvider')]
    public function testTimeRuleTheValidatorNeverGivesIsRefused(mixed $pivotTimeRule): void
    {
        $this->expectException(LogicException::class);

        $this->exportThroughMapDefinition(['mapName' => 'my_car', 'time_ranges' => [$pivotTimeRule]]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function geolocatedObjectTheValidatorRefusesProvider(): iterable
    {
        yield 'object that is not an object' => ['Van'];
        yield 'object without a name' => [['enable_sandbox' => true]];
        yield 'object whose name is not a string' => [['name' => 42, 'enable_sandbox' => true]];
    }

    #[DataProvider('geolocatedObjectTheValidatorRefusesProvider')]
    public function testGeolocatedObjectTheValidatorNeverGivesIsRefused(mixed $pivotObject): void
    {
        $this->expectException(LogicException::class);

        $this->exportThroughMapDefinition(['mapName' => 'my_car', 'objects' => [$pivotObject]]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function lastKnownPositionMaxAgeProvider(): iterable
    {
        yield 'twenty minutes' => [1200];
        yield 'zero removes the marker at the first failure' => [0];
    }

    #[DataProvider('lastKnownPositionMaxAgeProvider')]
    public function testLastKnownPositionMaxAgeIsStoredAndExportedAfterTheRefreshInterval(int $lastKnownPositionMaxAge): void
    {
        $pivotMapConfiguration = [
            'mapName' => 'my_car',
            'refresh_interval' => 5000,
            'last_known_position_max_age' => $lastKnownPositionMaxAge,
            'objects' => [],
        ];

        $exportedMapConfiguration = $this->exportThroughMapDefinition($pivotMapConfiguration);

        $this->assertSame($lastKnownPositionMaxAge, $exportedMapConfiguration['last_known_position_max_age']);
        $this->assertSame(
            ['mapName', 'default_latitude', 'default_longitude', 'default_zoom_level', 'refresh_interval', 'last_known_position_max_age', 'time_ranges', 'objects'],
            array_keys($exportedMapConfiguration),
        );
        $this->assertMapIsServedTheSameAndExportIsStable($pivotMapConfiguration, $exportedMapConfiguration);
    }

    public function testMissingLastKnownPositionMaxAgeIsStoredAsTheDefault(): void
    {
        $exportedMapConfiguration = $this->exportThroughMapDefinition(['mapName' => 'my_car']);

        $this->assertSame(600, $exportedMapConfiguration['last_known_position_max_age']);
    }

    public function testCustomMessageIsKeptWhenItIsAString(): void
    {
        $exportedMapConfiguration = $this->exportThroughMapDefinition(['mapName' => 'my_car', 'custom_message' => 'Véhicule non disponible']);

        $this->assertSame('Véhicule non disponible', $exportedMapConfiguration['custom_message']);
    }

    public function testMapDefinitionKeepsItsCreationDate(): void
    {
        $createdAt = new DateTimeImmutable('2026-12-06 10:00:00');

        $mapDefinition = $this->converter->toMapDefinition(PivotMapConfigurationCompleter::completeMapForStorage(['mapName' => 'my_car']), $createdAt);

        $this->assertSame($createdAt, $mapDefinition->getCreatedAt());
        $this->assertSame($createdAt, $mapDefinition->getUpdatedAt());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function exampleMapProvider(): iterable
    {
        $exampleFileRelativePaths = ['tests/Fixtures/geoloc_test.json', 'geoloc.example.json', 'GEOLOC_OBJECTS.example.json'];

        foreach ($exampleFileRelativePaths as $exampleFileRelativePath) {
            foreach (self::readExampleFile($exampleFileRelativePath) as $pivotMapConfiguration) {
                yield $exampleFileRelativePath . ' ' . $pivotMapConfiguration['mapName'] => [$exampleFileRelativePath, $pivotMapConfiguration['mapName']];
            }
        }
    }

    #[DataProvider('exampleMapProvider')]
    public function testExampleMapIsServedTheSameAfterConversion(string $exampleFileRelativePath, string $mapName): void
    {
        $pivotMapConfiguration = array_find(
            self::readExampleFile($exampleFileRelativePath),
            static fn(array $candidateMapConfiguration) => $candidateMapConfiguration['mapName'] === $mapName,
        );
        $this->assertIsArray($pivotMapConfiguration);

        $exportedMapConfiguration = $this->exportThroughMapDefinition($pivotMapConfiguration);

        $this->assertMapIsServedTheSameAndExportIsStable($pivotMapConfiguration, $exportedMapConfiguration);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function readExampleFile(string $exampleFileRelativePath): array
    {
        $exampleFileContent = file_get_contents(dirname(__DIR__, 3) . '/' . $exampleFileRelativePath);
        if (!is_string($exampleFileContent)) {
            throw new \RuntimeException(sprintf('Cannot read %s', $exampleFileRelativePath));
        }

        return json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $pivotMapConfiguration
     * @return array<string, mixed>
     */
    private function exportThroughMapDefinition(array $pivotMapConfiguration): array
    {
        return $this->exportThroughMapDefinitionAsGiven(PivotMapConfigurationCompleter::completeMapForStorage($pivotMapConfiguration));
    }

    /**
     * @param array<string, mixed> $pivotMapConfiguration
     * @return array<string, mixed>
     */
    private function exportThroughMapDefinitionAsGiven(array $pivotMapConfiguration): array
    {
        $mapDefinition = $this->converter->toMapDefinition($pivotMapConfiguration, new DateTimeImmutable('2026-12-06 10:00:00'));

        return $this->converter->toPivot($mapDefinition, $mapDefinition->getGeolocatedObjects()->getValues());
    }

    /**
     * @param array<string, mixed> $pivotMapConfiguration
     * @param array<string, mixed> $exportedMapConfiguration
     */
    private function assertMapIsServedTheSameAndExportIsStable(array $pivotMapConfiguration, array $exportedMapConfiguration): void
    {
        $this->assertEquals(
            $this->buildMapConfig($pivotMapConfiguration),
            $this->buildMapConfig($exportedMapConfiguration),
        );
        $this->assertSame($exportedMapConfiguration, $this->exportThroughMapDefinition($exportedMapConfiguration));
    }

    /**
     * @param array<string, mixed> $pivotMapConfiguration
     */
    private function buildMapConfig(array $pivotMapConfiguration): MapConfigInterface
    {
        $builder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource([$pivotMapConfiguration]));

        return $builder->buildMapConfig($pivotMapConfiguration['mapName']);
    }
}
