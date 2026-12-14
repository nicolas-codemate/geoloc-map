<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\GeolocatedObjectInterface;
use App\Model\ManualClosure;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\DatabaseMapConfigurationSource;
use App\Service\GeolocatedObjectDefinitionLoader;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Service\MapConfigurationSourceInterface;
use App\Service\MapDefinitionConverter;
use App\Service\PivotMapConfigurationValidator;
use App\Service\StoredMapPivotReader;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

class DatabaseMapConfigurationSourceTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string FLEET_MAP_NAME = 'delivery_fleet';

    private const string SECRET_API_KEY = 'secret-api-key-4f9c2b';

    private DatabaseMapConfigurationSource $databaseSource;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
        $this->createDatabaseSchema(self::bootKernel());

        $this->databaseSource = static::getContainer()->get(DatabaseMapConfigurationSource::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testFindByMapNameReturnsTheMatchingMapConfiguration(): void
    {
        $this->storeMapConfigurations([
            ['mapName' => 'first_map', 'default_zoom_level' => 10],
            ['mapName' => 'second_map', 'default_zoom_level' => 14],
        ]);

        $mapConfiguration = $this->databaseSource->findByMapName('second_map');

        $this->assertSame([
            'mapName' => 'second_map',
            'default_latitude' => 0.0,
            'default_longitude' => 0.0,
            'default_zoom_level' => 14,
            'refresh_interval' => 5000,
            'last_known_position_max_age' => 600,
            'time_ranges' => [],
            'objects' => [],
        ], $mapConfiguration);
    }

    public function testFindByMapNameReturnsNullForAnUnknownMapName(): void
    {
        $this->storeMapConfigurations([['mapName' => 'first_map']]);

        $this->assertNull($this->databaseSource->findByMapName('unknown_map'));
    }

    public function testFindManualClosureByMapNameReturnsTheStoredClosureOfThatMapOnly(): void
    {
        $this->storeMapConfigurations([['mapName' => 'closed_map'], ['mapName' => 'open_map']]);
        $closedAt = new DateTimeImmutable('2025-06-13 09:00:00', new DateTimeZone('Europe/Paris'));
        $reopensAt = new DateTimeImmutable('2025-06-16 08:00:00', new DateTimeZone('Europe/Paris'));
        $this->closeStoredMapManually('closed_map', $closedAt, $reopensAt);

        $manualClosure = $this->databaseSource->findManualClosureByMapName('closed_map');

        $this->assertNotNull($manualClosure);
        $this->assertSame($closedAt->getTimestamp(), $manualClosure->startedAt->getTimestamp());
        $this->assertSame($reopensAt->getTimestamp(), $manualClosure->reopensAt?->getTimestamp());
        $this->assertNull($this->databaseSource->findManualClosureByMapName('open_map'));
        $this->assertNull($this->databaseSource->findManualClosureByMapName('unknown_map'));
    }

    public function testFindAllReturnsEveryMapConfigurationInInsertionOrder(): void
    {
        $this->storeMapConfigurations([['mapName' => 'zeta_map'], ['mapName' => 'alpha_map']]);

        $this->assertSame(['zeta_map', 'alpha_map'], $this->extractMapNames($this->databaseSource->findAll()));
    }

    public function testFindAllReturnsNothingOnAnEmptyBase(): void
    {
        $this->assertSame([], $this->databaseSource->findAll());
    }

    public function testFindByMapNameSkipsAnObjectThatCannotBeDecryptedAndLogsAnError(): void
    {
        $this->storeFleetMaps();
        $this->alterStoredQueryParameters('Truck');
        $bufferingLogger = new BufferingLogger();

        $mapConfiguration = $this->createDatabaseSourceLoggingTo($bufferingLogger)->findByMapName(self::FLEET_MAP_NAME);

        $this->assertNotNull($mapConfiguration);
        $this->assertSame([$this->buildFleetObject('Van'), $this->buildFleetObject('Bike')], $mapConfiguration['objects']);
        $this->assertOneDecryptionErrorNamesTheTruckWithoutAnySecret($bufferingLogger->cleanLogs());
    }

    public function testFindByMapNameSkipsAnObjectWhoseParametersWereLeftInClear(): void
    {
        $this->storeFleetMaps();
        $this->getDatabaseConnection()->executeStatement(
            'UPDATE geolocated_object_definition SET query_parameters = ? WHERE name = ?',
            [json_encode(['api_key' => self::SECRET_API_KEY], JSON_THROW_ON_ERROR), 'Truck'],
        );
        $bufferingLogger = new BufferingLogger();

        $mapConfiguration = $this->createDatabaseSourceLoggingTo($bufferingLogger)->findByMapName(self::FLEET_MAP_NAME);

        $this->assertNotNull($mapConfiguration);
        $this->assertSame([$this->buildFleetObject('Van'), $this->buildFleetObject('Bike')], $mapConfiguration['objects']);
        $this->assertOneDecryptionErrorNamesTheTruckWithoutAnySecret($bufferingLogger->cleanLogs());
    }

    public function testFindAllSkipsAnObjectThatCannotBeDecryptedAndLogsAnError(): void
    {
        $this->storeFleetMaps();
        $this->alterStoredQueryParameters('Truck');
        $bufferingLogger = new BufferingLogger();

        $mapConfigurations = $this->createDatabaseSourceLoggingTo($bufferingLogger)->findAll();

        $this->assertSame([self::FLEET_MAP_NAME, 'parked_map'], $this->extractMapNames($mapConfigurations));
        $this->assertSame([$this->buildFleetObject('Van'), $this->buildFleetObject('Bike')], $mapConfigurations[0]['objects']);
        $this->assertSame([$this->buildFleetObject('Scooter')], $mapConfigurations[1]['objects']);
        $this->assertOneDecryptionErrorNamesTheTruckWithoutAnySecret($bufferingLogger->cleanLogs());
    }

    public function testFindSourceRevisionsByMapNameReturnsTheRevisionOfEachObjectEvenWhenItCannotBeDecrypted(): void
    {
        $this->storeFleetMaps();
        $this->alterStoredQueryParameters('Truck');

        $sourceRevisionsByObjectName = $this->databaseSource->findSourceRevisionsByMapName(self::FLEET_MAP_NAME);

        $this->assertSame(['Van', 'Truck', 'Bike'], array_keys($sourceRevisionsByObjectName));
        $this->assertSame($this->fetchStoredSourceRevisionsByObjectName(self::FLEET_MAP_NAME), $sourceRevisionsByObjectName);
        foreach ($sourceRevisionsByObjectName as $sourceRevision) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $sourceRevision);
        }
    }

    public function testFindSourceRevisionsByMapNameReturnsNothingForAnUnknownMapOrOneWithoutObject(): void
    {
        $this->storeMapConfigurations([['mapName' => 'empty_map']]);

        $this->assertSame([], $this->databaseSource->findSourceRevisionsByMapName('unknown_map'));
        $this->assertSame([], $this->databaseSource->findSourceRevisionsByMapName('empty_map'));
    }

    public function testJsonSourceHasNoSourceRevision(): void
    {
        $this->assertSame([], (new JsonMapConfigurationSource([['mapName' => 'first_map']]))->findSourceRevisionsByMapName('first_map'));
    }

    public function testObjectsBuiltFromTheDatabaseAreKeyedByTheirSourceRevisionAndThoseBuiltFromJsonByTheirFingerprint(): void
    {
        $pivotMapConfiguration = [
            'mapName' => 'tracked_map',
            'objects' => [
                ['name' => 'Van', 'url' => 'https://api.example.com/van', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
                ['name' => 'Bike', 'url' => 'https://api.example.com/bike', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
        ];
        $this->storeMapConfigurations([$pivotMapConfiguration]);

        $databaseObjects = $this->createMapConfigBuilder($this->databaseSource)->buildMapConfig('tracked_map')->geolocatedObjects;
        $jsonObjects = $this->createMapConfigBuilder(new JsonMapConfigurationSource([$pivotMapConfiguration]))->buildMapConfig('tracked_map')->geolocatedObjects;

        $this->assertSame(
            array_values($this->fetchStoredSourceRevisionsByObjectName('tracked_map')),
            array_map(static fn(GeolocatedObjectInterface $object): string => $object->sourceStatusKey, $databaseObjects),
        );
        $this->assertCount(2, $jsonObjects);
        foreach ($jsonObjects as $jsonObject) {
            $this->assertSame($jsonObject->definitionFingerprint, $jsonObject->sourceStatusKey);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exampleFileProvider(): iterable
    {
        yield 'test fixture' => ['tests/Fixtures/geoloc_test.json'];
        yield 'acceptance example' => ['geoloc.example.json'];
        yield 'example with several time slots' => ['GEOLOC_OBJECTS.example.json'];
    }

    #[DataProvider('exampleFileProvider')]
    public function testExampleFileIsServedTheSameFromTheDatabaseAndExportsTheSameAfterReimport(string $exampleFileRelativePath): void
    {
        $pivotMapConfigurations = $this->readExampleFile($exampleFileRelativePath);
        $validationResult = static::getContainer()->get(PivotMapConfigurationValidator::class)->validate($pivotMapConfigurations);
        $this->assertSame([], $validationResult->errors);
        $this->storeMapConfigurations($validationResult->normalizedMapConfigurations);

        $exportedMapConfigurations = $this->databaseSource->findAll();

        $this->assertSame($this->extractMapNames($pivotMapConfigurations), $this->extractMapNames($exportedMapConfigurations));

        $jsonMapConfigBuilder = $this->createMapConfigBuilder(new JsonMapConfigurationSource($pivotMapConfigurations));
        $databaseMapConfigBuilder = $this->createMapConfigBuilder($this->databaseSource);
        $databaseWithoutSourceRevisionsMapConfigBuilder = $this->createMapConfigBuilder($this->createSourceWithoutSourceRevisions($this->databaseSource));
        foreach ($this->extractMapNames($pivotMapConfigurations) as $mapName) {
            $databaseMapConfig = $databaseMapConfigBuilder->buildMapConfig($mapName);
            foreach ($databaseMapConfig->geolocatedObjects as $databaseObject) {
                $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $databaseObject->sourceStatusKey);
            }

            $this->assertEquals(
                $jsonMapConfigBuilder->buildMapConfig($mapName),
                $databaseWithoutSourceRevisionsMapConfigBuilder->buildMapConfig($mapName),
                sprintf('Map "%s" is not served the same from the database', $mapName),
            );
        }

        $this->deleteEveryMap();
        $this->storeMapConfigurations($exportedMapConfigurations);

        $this->assertSame($exportedMapConfigurations, $this->databaseSource->findAll());
    }

    private function storeFleetMaps(): void
    {
        $this->storeMapConfigurations([
            [
                'mapName' => self::FLEET_MAP_NAME,
                'objects' => [$this->buildFleetObject('Van'), $this->buildFleetObject('Truck'), $this->buildFleetObject('Bike')],
            ],
            [
                'mapName' => 'parked_map',
                'objects' => [$this->buildFleetObject('Scooter')],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFleetObject(string $geolocatedObjectName): array
    {
        return [
            'name' => $geolocatedObjectName,
            'url' => 'https://api.example.com/' . strtolower($geolocatedObjectName),
            'query_params' => ['api_key' => self::SECRET_API_KEY],
            'enable_sandbox' => false,
        ];
    }

    private function createDatabaseSourceLoggingTo(BufferingLogger $bufferingLogger): DatabaseMapConfigurationSource
    {
        $container = static::getContainer();

        return new DatabaseMapConfigurationSource(
            $container->get(MapDefinitionRepository::class),
            $container->get(MapManualClosureRepository::class),
            new StoredMapPivotReader(
                $container->get(MapDefinitionRepository::class),
                $container->get(GeolocatedObjectDefinitionLoader::class),
                $container->get(MapDefinitionConverter::class),
            ),
            $bufferingLogger,
        );
    }

    /**
     * @param array<mixed> $logs BufferingLogger entries: level, message, context
     */
    private function assertOneDecryptionErrorNamesTheTruckWithoutAnySecret(array $logs): void
    {
        $errorLogs = array_values(array_filter($logs, static fn(array $log): bool => 'error' === $log[0]));
        $this->assertCount(1, $errorLogs);
        $this->assertStringStartsWith(
            sprintf('Geolocated object "Truck" (position 1) of map "%s" cannot be decrypted and is skipped: ', self::FLEET_MAP_NAME),
            $errorLogs[0][1],
        );
        $this->assertStringEndsWith(' Check GEOLOC_ENCRYPTION_KEY.', $errorLogs[0][1]);

        $encryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'];
        $this->assertIsString($encryptionKey);
        $this->assertNotSame('', $encryptionKey);
        foreach ($logs as [, $logMessage, $logContext]) {
            $loggedText = $logMessage . json_encode($logContext, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString(self::SECRET_API_KEY, $loggedText);
            $this->assertStringNotContainsString($encryptionKey, $loggedText);
        }
    }

    /**
     * @return array<string, string> keyed by object name, in display order
     */
    private function fetchStoredSourceRevisionsByObjectName(string $mapName): array
    {
        /** @var array<string, string> $sourceRevisionsByObjectName */
        $sourceRevisionsByObjectName = $this->getDatabaseConnection()->fetchAllKeyValue(
            'SELECT object.name, object.source_revision FROM geolocated_object_definition object INNER JOIN map_definition map ON map.id = object.map_definition_id WHERE map.name = ? ORDER BY object.position',
            [$mapName],
        );

        return $sourceRevisionsByObjectName;
    }

    private function deleteEveryMap(): void
    {
        $this->getDatabaseConnection()->executeStatement('DELETE FROM map_definition');
        $this->assertSame([], $this->databaseSource->findAll());
    }

    private function createSourceWithoutSourceRevisions(MapConfigurationSourceInterface $decoratedSource): MapConfigurationSourceInterface
    {
        return new class ($decoratedSource) implements MapConfigurationSourceInterface {
            public function __construct(private readonly MapConfigurationSourceInterface $decoratedSource)
            {
            }

            public function findByMapName(string $mapName): ?array
            {
                return $this->decoratedSource->findByMapName($mapName);
            }

            public function findAll(): array
            {
                return $this->decoratedSource->findAll();
            }

            public function findManualClosureByMapName(string $mapName): ?ManualClosure
            {
                return $this->decoratedSource->findManualClosureByMapName($mapName);
            }

            public function findSourceRevisionsByMapName(string $mapName): array
            {
                return [];
            }

            public function isFrozenUntilRestart(): bool
            {
                return $this->decoratedSource->isFrozenUntilRestart();
            }
        };
    }

    private function createMapConfigBuilder(MapConfigurationSourceInterface $mapConfigurationSource): MapConfigBuilder
    {
        return MapConfigBuilderFactory::build($mapConfigurationSource);
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     * @return list<string>
     */
    private function extractMapNames(array $pivotMapConfigurations): array
    {
        return array_map(
            static fn(array $pivotMapConfiguration): string => $pivotMapConfiguration['mapName'],
            $pivotMapConfigurations,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readExampleFile(string $exampleFileRelativePath): array
    {
        $exampleFileContent = file_get_contents(dirname(__DIR__, 2) . '/' . $exampleFileRelativePath);
        $this->assertIsString($exampleFileContent);

        return json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);
    }
}
