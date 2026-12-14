<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class SourceRevisionMigrationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_SOURCE_REVISION = 'App\Migrations\Version20261213230000';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationGivesEachExistingObjectItsOwnSourceRevisionAndKeepsEveryOtherColumn(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_SOURCE_REVISION);
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at) VALUES (1, 'first_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-14 10:00:00', '2026-12-14 10:00:00')");
        $connection->executeStatement("INSERT INTO geolocated_object_definition (id, map_definition_id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled) VALUES (10, 1, 0, 'Truck', 'https://api.example.com/truck', x'0102030405', 'lat', 'lng', 0), (11, 1, 1, 'Scooter', NULL, NULL, NULL, NULL, 1)");
        $rowsBeforeMigration = $connection->fetchAllAssociative('SELECT * FROM geolocated_object_definition ORDER BY id');

        $this->migrateDatabaseSuccessfully($kernel);

        $rowsAfterMigration = $connection->fetchAllAssociative('SELECT * FROM geolocated_object_definition ORDER BY id');
        $this->assertCount(2, $rowsAfterMigration);
        $sourceRevisions = array_column($rowsAfterMigration, 'source_revision');
        foreach ($sourceRevisions as $sourceRevision) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $sourceRevision);
        }
        $this->assertNotSame($sourceRevisions[0], $sourceRevisions[1]);
        foreach ($rowsAfterMigration as $rowIndex => $rowAfterMigration) {
            unset($rowAfterMigration['source_revision']);
            $this->assertSame($rowsBeforeMigration[$rowIndex], $rowAfterMigration);
        }
    }

    public function testMigratedTableStillCascadesTheDeletionOfAMap(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_SOURCE_REVISION);
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at) VALUES (1, 'first_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-14 10:00:00', '2026-12-14 10:00:00')");
        $connection->executeStatement("INSERT INTO geolocated_object_definition (id, map_definition_id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled) VALUES (10, 1, 0, 'Scooter', NULL, NULL, NULL, NULL, 1)");

        $this->migrateDatabaseSuccessfully($kernel);
        $this->assertSame(1, $this->countRows('geolocated_object_definition'));

        $connection->executeStatement('DELETE FROM map_definition WHERE id = 1');

        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function objectsDeletedBeforeTheMigrationProvider(): iterable
    {
        yield 'the object with the highest id' => ['DELETE FROM geolocated_object_definition WHERE id = 11'];
        yield 'every object' => ['DELETE FROM geolocated_object_definition'];
    }

    #[DataProvider('objectsDeletedBeforeTheMigrationProvider')]
    public function testMigrationNeverGivesTheIdOfADeletedObjectAgain(string $deletionBeforeTheMigration): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_SOURCE_REVISION);
        $connection = $this->getDatabaseConnection();
        $this->insertMapWithTwoObjectsBeforeTheSourceRevision($connection);
        $connection->executeStatement($deletionBeforeTheMigration);

        $this->migrateDatabaseSuccessfully($kernel);

        $connection->executeStatement("INSERT INTO geolocated_object_definition (map_definition_id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled, source_revision) VALUES (1, 2, 'Created after the migration', NULL, NULL, NULL, NULL, 1, '0123456789abcdef0123456789abcdef')");
        $this->assertSame(12, (int) $connection->lastInsertId());
    }

    public function testRevertedMigrationNeverGivesTheIdOfADeletedObjectAgain(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_SOURCE_REVISION);
        $this->insertMapWithTwoObjectsBeforeTheSourceRevision($this->getDatabaseConnection());
        $this->migrateDatabaseSuccessfully($kernel);
        $this->getDatabaseConnection()->executeStatement('DELETE FROM geolocated_object_definition WHERE id = 11');

        // A migration that already ran cannot run again in the same kernel.
        self::ensureKernelShutdown();
        $this->migrateDatabaseSuccessfully(self::bootKernel(), self::MIGRATION_BEFORE_SOURCE_REVISION);

        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO geolocated_object_definition (map_definition_id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled) VALUES (1, 2, 'Created after the revert', NULL, NULL, NULL, NULL, 1)");
        $this->assertSame(12, (int) $connection->lastInsertId());
    }

    private function insertMapWithTwoObjectsBeforeTheSourceRevision(Connection $connection): void
    {
        $connection->executeStatement("INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at) VALUES (1, 'first_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-14 10:00:00', '2026-12-14 10:00:00')");
        $connection->executeStatement("INSERT INTO geolocated_object_definition (id, map_definition_id, position, name, url, query_parameters, latitude_json_path, longitude_json_path, sandbox_enabled) VALUES (10, 1, 0, 'Truck', NULL, NULL, NULL, NULL, 1), (11, 1, 1, 'Deleted bike', NULL, NULL, NULL, NULL, 1)");
    }
}
