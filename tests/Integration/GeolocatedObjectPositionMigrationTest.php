<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class GeolocatedObjectPositionMigrationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_UNIQUE_POSITIONS = 'App\Migrations\Version20261214090000';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationRenumbersDuplicatedPositionsPerMapInTheirStoredOrderAndKeepsEveryObject(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_UNIQUE_POSITIONS);
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at) VALUES (1, 'first_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00'), (2, 'second_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00')");
        $connection->executeStatement("INSERT INTO geolocated_object_definition (id, map_definition_id, position, name, sandbox_enabled, source_revision) VALUES (10, 1, 1, 'Van', 1, 'revision'), (11, 1, 1, 'Truck', 1, 'revision'), (12, 1, 0, 'Bike', 1, 'revision'), (13, 2, 0, 'Boat', 1, 'revision'), (14, 2, 1, 'Plane', 1, 'revision')");

        $this->migrateDatabaseSuccessfully($kernel);

        $this->assertSame(
            [
                ['id' => 12, 'position' => 0, 'name' => 'Bike'],
                ['id' => 10, 'position' => 1, 'name' => 'Van'],
                ['id' => 11, 'position' => 2, 'name' => 'Truck'],
                ['id' => 13, 'position' => 0, 'name' => 'Boat'],
                ['id' => 14, 'position' => 1, 'name' => 'Plane'],
            ],
            array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'position' => (int) $row['position'], 'name' => $row['name']],
                $connection->fetchAllAssociative('SELECT id, position, name FROM geolocated_object_definition ORDER BY map_definition_id, position'),
            ),
        );
    }
}
