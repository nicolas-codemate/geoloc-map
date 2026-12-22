<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Repository\MapDefinitionRepository;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;

class QueryParametersEncryptionTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MAP_NAME = 'delivery_van';

    private const string SECRET_API_KEY = 'secret-api-key-4f9c2b';

    private const string SECRET_UNIT = 'metric-7d1e';

    private const array QUERY_PARAMETERS_WITH_SECRETS = ['api_key' => self::SECRET_API_KEY, 'units' => [self::SECRET_UNIT]];

    private const string MIGRATION_BEFORE_ENCRYPTION = 'App\Migrations\Version20261206145957';

    private const string ENCRYPTION_MIGRATION = 'App\Migrations\Version20261206164158';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testStoredQueryParametersAppearInNoDatabaseFile(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapWithOneGeolocatedObject(self::QUERY_PARAMETERS_WITH_SECRETS);

        $this->assertDatabaseFilesHoldTheMapNameButNoSecret();
        $this->assertFalse(json_validate($this->fetchRawQueryParameters('Van')));
    }

    public function testQueryParametersAreReadBackAsStored(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([[
            'mapName' => self::MAP_NAME,
            'objects' => [
                ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => self::QUERY_PARAMETERS_WITH_SECRETS],
                ['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => []],
                ['name' => 'Bike', 'url' => 'https://api.example.com/bike'],
            ],
        ]]);

        $geolocatedObjects = $this->findStoredGeolocatedObjects();

        $this->assertCount(3, $geolocatedObjects);
        $this->assertSame(self::QUERY_PARAMETERS_WITH_SECRETS, $geolocatedObjects[0]->getQueryParameters());
        $this->assertSame([], $geolocatedObjects[1]->getQueryParameters());
        $this->assertNull($geolocatedObjects[2]->getQueryParameters());
    }

    public function testAlteredStoredValueIsRefused(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapWithOneGeolocatedObject(self::QUERY_PARAMETERS_WITH_SECRETS);

        $this->alterStoredQueryParameters('Van');

        $this->expectException(DecryptionFailedException::class);

        $this->findStoredGeolocatedObjects();
    }

    public function testValueStoredWithAnotherKeyIsRefused(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapWithOneGeolocatedObject(self::QUERY_PARAMETERS_WITH_SECRETS);

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();

        $this->expectException(DecryptionFailedException::class);

        $this->findStoredGeolocatedObjects();
    }

    public function testMigrationEncryptsQueryParametersStoredBefore(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_ENCRYPTION);
        // Three rows written to the main file like an old base: SQLite happens to overwrite the space freed by a single small row.
        $this->insertPlaintextMapWithThreeGeolocatedObjects();
        $this->getDatabaseConnection()->executeStatement('PRAGMA wal_checkpoint(TRUNCATE)');

        $this->migrateDatabaseSuccessfully($kernel);

        $this->assertDatabaseFilesHoldTheMapNameButNoSecret();
        $geolocatedObjects = $this->findStoredGeolocatedObjects();
        $this->assertCount(3, $geolocatedObjects);
        foreach ($geolocatedObjects as $geolocatedObject) {
            $this->assertSame(self::QUERY_PARAMETERS_WITH_SECRETS, $geolocatedObject->getQueryParameters());
        }
    }

    public function testMigrationWithoutKeyStopsWithAReadableMessageAndLeavesThePlaintextRows(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_ENCRYPTION);
        $this->insertPlaintextMapWithThreeGeolocatedObjects();
        $appliedMigrationCount = $this->countRows('doctrine_migration_versions');
        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        $kernelWithoutKey = self::bootKernel();

        $migrationOutput = new BufferedOutput();
        $exitCode = $this->runDoctrineMigrations($kernelWithoutKey, output: $migrationOutput);

        $this->assertNotSame(0, $exitCode);
        $flattenedMigrationOutput = (string) preg_replace('/\s+/', ' ', $migrationOutput->fetch());
        $this->assertStringContainsString(
            'The query parameters stored before encryption cannot be encrypted: the encryption key is missing or invalid. Set GEOLOC_ENCRYPTION_KEY, or write the key to the file "encryption.key" of the data directory, then start again.',
            $flattenedMigrationOutput,
        );
        $this->assertStringNotContainsString('geoloc_master', $flattenedMigrationOutput);
        $this->assertStringNotContainsString($this->dataDirectory, $flattenedMigrationOutput);
        $this->assertSame($appliedMigrationCount, $this->countRows('doctrine_migration_versions'));
        $this->assertSame(json_encode(self::QUERY_PARAMETERS_WITH_SECRETS, JSON_THROW_ON_ERROR), $this->fetchRawQueryParameters('Van'));
    }

    public function testEncryptionMigrationCannotBeReverted(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_ENCRYPTION);
        $this->insertPlaintextMapWithThreeGeolocatedObjects();
        $this->migrateDatabaseSuccessfully($kernel, self::ENCRYPTION_MIGRATION);

        $appliedMigrationCount = $this->countRows('doctrine_migration_versions');
        self::ensureKernelShutdown();
        $kernelWithFreshMigrations = self::bootKernel();
        $revertOutput = new BufferedOutput();
        $this->assertNotSame(0, $this->runDoctrineMigrations($kernelWithFreshMigrations, self::MIGRATION_BEFORE_ENCRYPTION, output: $revertOutput));
        $this->assertStringContainsString('Decrypting would write the API keys of the sources back in clear.', $revertOutput->fetch());
        $this->assertSame($appliedMigrationCount, $this->countRows('doctrine_migration_versions'));
        $this->assertFalse(json_validate($this->fetchRawQueryParameters('Van')));
    }

    /**
     * @param array<mixed> $queryParameters
     */
    private function storeMapWithOneGeolocatedObject(array $queryParameters): void
    {
        $this->storeMapConfigurations([[
            'mapName' => self::MAP_NAME,
            'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => $queryParameters]],
        ]]);
    }

    private function insertPlaintextMapWithThreeGeolocatedObjects(): void
    {
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement(
            "INSERT INTO map_definition (name, default_latitude, default_longitude, default_zoom_level, refresh_interval, created_at, updated_at) VALUES (?, 48.8575, 2.3514, 12, 5000, '2026-12-06 10:00:00', '2026-12-06 10:00:00')",
            [self::MAP_NAME],
        );
        $mapDefinitionId = $connection->lastInsertId();
        $plaintextQueryParameters = json_encode(self::QUERY_PARAMETERS_WITH_SECRETS, JSON_THROW_ON_ERROR);

        foreach (['Van', 'Truck', 'Bike'] as $position => $geolocatedObjectName) {
            $connection->executeStatement(
                "INSERT INTO geolocated_object_definition (map_definition_id, position, name, url, query_parameters, sandbox_enabled) VALUES (?, ?, ?, 'https://api.example.com/vehicle', ?, 0)",
                [$mapDefinitionId, $position, $geolocatedObjectName, $plaintextQueryParameters],
            );
        }
    }

    /**
     * @return list<GeolocatedObjectDefinition>
     */
    private function findStoredGeolocatedObjects(): array
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();

        $mapDefinitionRepository = static::getContainer()->get(MapDefinitionRepository::class);
        $this->assertInstanceOf(MapDefinitionRepository::class, $mapDefinitionRepository);
        $mapDefinition = $mapDefinitionRepository->findOneWithTimeRulesByName(self::MAP_NAME);
        $this->assertInstanceOf(MapDefinition::class, $mapDefinition);

        return array_values($mapDefinition->getGeolocatedObjects()->toArray());
    }

    private function fetchRawQueryParameters(string $geolocatedObjectName): string
    {
        $rawQueryParameters = $this->getDatabaseConnection()->fetchOne(
            'SELECT query_parameters FROM geolocated_object_definition WHERE name = ?',
            [$geolocatedObjectName],
        );
        $this->assertIsString($rawQueryParameters);

        return $rawQueryParameters;
    }

    private function assertDatabaseFilesHoldTheMapNameButNoSecret(): void
    {
        $this->getDatabaseConnection()->executeStatement('PRAGMA wal_checkpoint(TRUNCATE)');

        $databaseFilePaths = glob($this->dataDirectory . '/geoloc-map.sqlite*');
        $this->assertIsArray($databaseFilePaths);
        $this->assertNotEmpty($databaseFilePaths);

        $contentOfEveryDatabaseFile = '';
        foreach ($databaseFilePaths as $databaseFilePath) {
            $contentOfEveryDatabaseFile .= file_get_contents($databaseFilePath);
        }

        // assertStringNotContainsString() would print the whole binary file on failure.
        $this->assertTrue(str_contains($contentOfEveryDatabaseFile, self::MAP_NAME), 'The map name is missing from the database files.');
        $this->assertSame(0, substr_count($contentOfEveryDatabaseFile, self::SECRET_API_KEY), 'The API key is readable in the database files.');
        $this->assertSame(0, substr_count($contentOfEveryDatabaseFile, self::SECRET_UNIT), 'The unit is readable in the database files.');
    }
}
