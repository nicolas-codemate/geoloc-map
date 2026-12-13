<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ManualClosureTableMigrationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_CLOSURE_TABLE = 'App\Migrations\Version20261213170000';

    private const string MIGRATION_BEFORE_CLOSURE_COLUMNS = 'App\Migrations\Version20261208120000';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationMovesEveryClosureToItsTableAndKeepsTheMapsAndTheirChildRows(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_CLOSURE_TABLE);
        $this->insertMapWithClosure(1, 'ongoing_map', "'2026-12-12 09:00:00'", "'2026-12-20 09:00:00'");
        $this->insertMapWithClosure(2, 'open_ended_map', "'2026-12-12 09:00:00'", 'NULL');
        $this->insertMapWithClosure(3, 'past_map', "'2026-11-01 09:00:00'", "'2026-11-02 09:00:00'");
        $this->insertMapWithClosure(4, 'open_map', 'NULL', 'NULL');
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO time_rule_definition (id, map_definition_id, position, days, mode, time_slots) VALUES (10, 1, 0, '[\"Monday\"]', 'open_all_day', '[]')");

        $this->migrateDatabaseSuccessfully($kernel);

        $this->assertSame([
            ['map_name' => 'ongoing_map', 'started_at' => '2026-12-12 09:00:00', 'reopens_at' => '2026-12-20 09:00:00'],
            ['map_name' => 'open_ended_map', 'started_at' => '2026-12-12 09:00:00', 'reopens_at' => null],
            ['map_name' => 'past_map', 'started_at' => '2026-11-01 09:00:00', 'reopens_at' => '2026-11-02 09:00:00'],
        ], $connection->fetchAllAssociative('SELECT map_name, started_at, reopens_at FROM map_manual_closure ORDER BY map_name'));
        $this->assertSame(
            ['ongoing_map', 'open_ended_map', 'past_map', 'open_map'],
            $this->fetchStoredMapNamesOrderedBy('id'),
        );
        $this->assertSame(1, $this->countRows('time_rule_definition'));
        $this->assertSame([], $connection->fetchFirstColumn("SELECT name FROM pragma_table_info('map_definition') WHERE name LIKE 'manual_closure_%'"));
    }

    public function testMigratingDownPutsTheClosuresBackOnTheirMapAndDropsTheTable(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel);
        $connection = $this->getDatabaseConnection();
        $this->insertMapWithoutClosureColumns(1, 'ongoing_map');
        $this->insertMapWithoutClosureColumns(2, 'open_map');
        $connection->executeStatement("INSERT INTO map_manual_closure (map_name, started_at, reopens_at) VALUES ('ongoing_map', '2026-12-12 09:00:00', '2026-12-20 09:00:00')");
        $connection->executeStatement("INSERT INTO time_rule_definition (id, map_definition_id, position, days, mode, time_slots) VALUES (10, 1, 0, '[\"Monday\"]', 'open_all_day', '[]')");

        // A migration that already ran is frozen: a fresh kernel is needed to run it backwards.
        self::ensureKernelShutdown();
        $this->migrateDatabaseSuccessfully(self::bootKernel(), self::MIGRATION_BEFORE_CLOSURE_TABLE);
        $connection = $this->getDatabaseConnection();

        $this->assertSame([
            ['name' => 'ongoing_map', 'manual_closure_started_at' => '2026-12-12 09:00:00', 'manual_closure_reopens_at' => '2026-12-20 09:00:00'],
            ['name' => 'open_map', 'manual_closure_started_at' => null, 'manual_closure_reopens_at' => null],
        ], $connection->fetchAllAssociative('SELECT name, manual_closure_started_at, manual_closure_reopens_at FROM map_definition ORDER BY id'));
        $this->assertFalse($connection->createSchemaManager()->tablesExist(['map_manual_closure']));
        $this->assertSame(1, $this->countRows('time_rule_definition'));
    }

    public function testDryRunOnAnEmptyBaseSucceedsAndCreatesNothing(): void
    {
        $kernel = self::bootKernel();

        $this->migrateDatabaseSuccessfully($kernel, dryRun: true);

        $this->assertFalse($this->getDatabaseConnection()->createSchemaManager()->tablesExist(['map_manual_closure']));
    }

    public function testDryRunOnABaseThatPredatesTheClosureColumnsSucceedsAndCreatesNothing(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_CLOSURE_COLUMNS);

        $this->migrateDatabaseSuccessfully($kernel, dryRun: true);

        $this->assertFalse($this->getDatabaseConnection()->createSchemaManager()->tablesExist(['map_manual_closure']));
    }

    private function insertMapWithClosure(int $mapId, string $mapName, string $startedAtSqlLiteral, string $reopensAtSqlLiteral): void
    {
        $this->getDatabaseConnection()->executeStatement(sprintf(
            "INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, manual_closure_started_at, manual_closure_reopens_at) VALUES (%d, '%s', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00', %s, %s)",
            $mapId,
            $mapName,
            $startedAtSqlLiteral,
            $reopensAtSqlLiteral,
        ));
    }

    private function insertMapWithoutClosureColumns(int $mapId, string $mapName): void
    {
        $this->getDatabaseConnection()->executeStatement(sprintf(
            "INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at) VALUES (%d, '%s', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00')",
            $mapId,
            $mapName,
        ));
    }
}
