<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\UnreadableConfigurationExportException;
use App\Repository\MapDefinitionRepository;
use App\Service\GeolocatedObjectDefinitionLoader;
use App\Service\MapConfigurationExporter;
use App\Service\MapDefinitionConverter;
use App\Service\StoredMapPivotReader;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

class MapConfigurationExporterTest extends KernelTestCase
{
    use DeliveryVanMapTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-4f9c2b';

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testEmptyBaseIsExportedAsAnEmptyList(): void
    {
        $this->assertSame("[]\n", $this->createExporter()->exportAsJson());
    }

    public function testExportOfTheTestFixtureDecodesBackToTheFixture(): void
    {
        $fixtureMapConfigurations = $this->readJsonFile(dirname(__DIR__) . '/Fixtures/geoloc_test.json');
        $this->storeMapConfigurations($fixtureMapConfigurations);

        $exportedJson = $this->createExporter()->exportAsJson();

        $this->assertStringEndsWith("]\n", $exportedJson);
        $this->assertSame($fixtureMapConfigurations, json_decode($exportedJson, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('"custom_message": "Aucun véhicule disponible"', $exportedJson);
        $this->assertStringContainsString('"url": "https://example.com/api"', $exportedJson);
    }

    public function testExportKeepsTheSingleSlotShapeAndListsSeveralSlots(): void
    {
        $this->storeMapConfigurations($this->readJsonFile(dirname(__DIR__, 2) . '/GEOLOC_OBJECTS.example.json'));

        $exportedMapConfigurations = json_decode($this->createExporter()->exportAsJson(), true, flags: JSON_THROW_ON_ERROR);

        $companyFleetTimeRanges = $exportedMapConfigurations[0]['time_ranges'];
        $this->assertSame(
            [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']],
            $companyFleetTimeRanges[0]['timeSlots'],
        );
        $this->assertSame(['days' => ['Saturday'], 'startTime' => '09:00', 'endTime' => '12:00'], $companyFleetTimeRanges[1]);
        $this->assertSame([], $exportedMapConfigurations[1]['time_ranges']);
        $this->assertFalse($exportedMapConfigurations[0]['objects'][0]['enable_sandbox']);
        $this->assertSame(
            ['device_id' => 'car_tracker_123', 'token' => 'bearer-token-here'],
            $exportedMapConfigurations[2]['objects'][0]['query_params'],
        );
    }

    public function testExportOfAManuallyClosedMapEqualsTheExportOfTheSameOpenMap(): void
    {
        $this->storeMapConfigurations($this->readJsonFile(dirname(__DIR__, 2) . '/GEOLOC_OBJECTS.example.json'));
        $exportOfTheOpenMaps = $this->createExporter()->exportAsJson();
        $firstMapName = json_decode($exportOfTheOpenMaps, true, flags: JSON_THROW_ON_ERROR)[0]['mapName'];

        $this->closeStoredMapManually($firstMapName, new DateTimeImmutable('2026-12-12 10:00:00'), new DateTimeImmutable('2026-12-15 08:00:00'));

        $this->assertSame($exportOfTheOpenMaps, $this->createExporter()->exportAsJson());
    }

    public function testWholeNumberCoordinatesKeepTheirDecimalPart(): void
    {
        $this->storeMapConfigurations([['mapName' => 'whole_coordinates', 'default_latitude' => 45.0, 'default_longitude' => 5.0]]);

        $exportedJson = $this->createExporter()->exportAsJson();

        $this->assertStringContainsString('"default_latitude": 45.0,', $exportedJson);
        $this->assertStringContainsString('"default_longitude": 5.0,', $exportedJson);
    }

    public function testQueryParametersAreExportedInClear(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $exportedJson = $this->createExporter()->exportAsJson();

        $this->assertStringContainsString('"api_key": "' . self::SECRET_API_KEY . '"', $exportedJson);
    }

    public function testObjectsThatCannotBeDecryptedRefuseTheExportAndAreNamed(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->storeMapConfigurations([[
            'mapName' => 'bike_fleet',
            'objects' => [
                ['name' => 'Bike', 'url' => 'https://api.example.com/bike', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
                ['name' => 'Scooter', 'url' => 'https://api.example.com/scooter', 'query_params' => ['api_key' => self::SECRET_API_KEY], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
        ]]);
        $this->alterStoredQueryParameters('Van');
        $this->alterStoredQueryParameters('Scooter');

        try {
            $this->createExporter()->exportAsJson();
            $this->fail('The export of objects that cannot be decrypted was not refused.');
        } catch (UnreadableConfigurationExportException $exception) {
            $this->assertSame(
                ['carte « delivery_van », objet « Van »', 'carte « bike_fleet », objet « Scooter »'],
                $exception->unreadableObjectLabels,
            );
            $this->assertSame(
                "L'export est impossible : 2 objets ne peuvent pas être déchiffrés. Vérifiez GEOLOC_ENCRYPTION_KEY.",
                $exception->getMessage(),
            );
            $this->assertStringNotContainsString(self::SECRET_API_KEY, $exception->getMessage() . implode("\n", $exception->unreadableObjectLabels));
        }
    }

    public function testObjectsDeletedByAnotherConnectionDuringTheExportStayInTheExport(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $managerRegistry = static::getContainer()->get('doctrine');
        $this->assertInstanceOf(ManagerRegistry::class, $managerRegistry);
        $objectsDeletingRepository = new class ($managerRegistry, $this->dataDirectory . '/geoloc-map.sqlite') extends MapDefinitionRepository {
            public function __construct(ManagerRegistry $managerRegistry, private readonly string $sqliteFilePath)
            {
                parent::__construct($managerRegistry);
            }

            public function findAllWithTimeRules(): array
            {
                $mapDefinitions = parent::findAllWithTimeRules();

                $concurrentConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->sqliteFilePath]);
                $concurrentConnection->executeStatement('DELETE FROM geolocated_object_definition');
                $concurrentConnection->close();

                return $mapDefinitions;
            }
        };

        $exportedMapConfigurations = json_decode($this->createExporter($objectsDeletingRepository)->exportAsJson(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
        $this->assertSame(['Van'], array_column($exportedMapConfigurations[0]['objects'], 'name'));
    }

    public function testExportFileNameHoldsTheCurrentDateAndTime(): void
    {
        $this->assertSame('geoloc-map-configuration-20261206-100000.json', $this->createExporter()->buildExportFileName());
    }

    private function createExporter(?MapDefinitionRepository $mapDefinitionRepository = null): MapConfigurationExporter
    {
        $container = static::getContainer();

        return new MapConfigurationExporter(
            new StoredMapPivotReader(
                $mapDefinitionRepository ?? $container->get(MapDefinitionRepository::class),
                $container->get(GeolocatedObjectDefinitionLoader::class),
                $container->get(MapDefinitionConverter::class),
            ),
            new MockClock('2026-12-06 10:00:00'),
            $this->getDatabaseConnection(),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readJsonFile(string $jsonFilePath): array
    {
        $jsonFileContent = file_get_contents($jsonFilePath);
        $this->assertIsString($jsonFileContent);

        return json_decode($jsonFileContent, true, flags: JSON_THROW_ON_ERROR);
    }
}
