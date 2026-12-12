<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Replays the table rebuild DBAL runs for many ALTER TABLE on SQLite.
 */
class SchemaRebuildKeepsChildRowsTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const array MAP_WITH_ONE_TIME_RULE_AND_ONE_GEOLOCATED_OBJECT = [
        'mapName' => 'delivery_van',
        'time_ranges' => [['days' => ['Monday'], 'startTime' => 'open']],
        'objects' => [['name' => 'Sandbox truck', 'enable_sandbox' => true]],
    ];

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testRebuildingTheMapTableDuringTheMigrationsCommandKeepsChildRows(): void
    {
        $kernel = self::bootKernel();
        $this->listenToMigrationsMigrated(function (): void {
            $this->storeMapConfigurations([self::MAP_WITH_ONE_TIME_RULE_AND_ONE_GEOLOCATED_OBJECT]);
            $this->rebuildMapDefinitionTable();
        });

        $this->createDatabaseSchema($kernel);

        $this->assertSame(1, $this->countRows('map_definition'));
        $this->assertSame(1, $this->countRows('time_rule_definition'));
        $this->assertSame(1, $this->countRows('geolocated_object_definition'));
    }

    public function testRebuildingTheMapTableOutsideTheMigrationsCommandDeletesChildRows(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([self::MAP_WITH_ONE_TIME_RULE_AND_ONE_GEOLOCATED_OBJECT]);

        $this->rebuildMapDefinitionTable();

        $this->assertSame(1, $this->countRows('map_definition'));
        $this->assertSame(0, $this->countRows('time_rule_definition'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    private function rebuildMapDefinitionTable(): void
    {
        $this->getDatabaseConnection()->transactional(static function (Connection $connection): void {
            $connection->executeStatement('CREATE TABLE map_definition_rebuilt (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(255) NOT NULL, default_latitude DOUBLE PRECISION NOT NULL, default_longitude DOUBLE PRECISION NOT NULL, default_zoom_level INTEGER NOT NULL, refresh_interval INTEGER NOT NULL, custom_message CLOB DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, last_known_position_max_age INTEGER DEFAULT 600 NOT NULL, time_rules_version INTEGER DEFAULT 1 NOT NULL, manual_closure_started_at DATETIME DEFAULT NULL, manual_closure_reopens_at DATETIME DEFAULT NULL)');
            $connection->executeStatement('INSERT INTO map_definition_rebuilt SELECT * FROM map_definition');
            $connection->executeStatement('DROP TABLE map_definition');
            $connection->executeStatement('ALTER TABLE map_definition_rebuilt RENAME TO map_definition');
        });
    }
}
