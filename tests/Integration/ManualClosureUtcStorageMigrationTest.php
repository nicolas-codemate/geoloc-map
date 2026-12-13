<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Repository\MapManualClosureRepository;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ManualClosureUtcStorageMigrationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_CLOSURE_COLUMNS = 'App\Migrations\Version20261208120000';

    private const string MIGRATION_BEFORE_UTC_STORAGE = 'App\Migrations\Version20261212190000';

    private const string LAST_MIGRATION_WITH_CLOSURE_COLUMNS = 'App\Migrations\Version20261213170000';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationConvertsTheStoredWallTimesToUtcWithoutShiftingTheInstants(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_UTC_STORAGE);
        $this->insertMapWithClosure(1, 'summer_map', "'2026-07-01 10:00:00'", "'2026-10-25 02:30:00'");
        $this->insertMapWithClosure(2, 'open_ended_map', "'2026-12-12 10:00:00'", 'NULL');
        $this->insertMapWithClosure(3, 'open_map', 'NULL', 'NULL');

        $this->migrateDatabaseSuccessfully($kernel, self::LAST_MIGRATION_WITH_CLOSURE_COLUMNS);

        $connection = $this->getDatabaseConnection();
        $storedRows = $connection->fetchAllAssociative('SELECT name, manual_closure_started_at, manual_closure_reopens_at FROM map_definition ORDER BY id');
        $this->assertSame([
            ['name' => 'summer_map', 'manual_closure_started_at' => '2026-07-01 08:00:00', 'manual_closure_reopens_at' => '2026-10-25 01:30:00'],
            ['name' => 'open_ended_map', 'manual_closure_started_at' => '2026-12-12 09:00:00', 'manual_closure_reopens_at' => null],
            ['name' => 'open_map', 'manual_closure_started_at' => null, 'manual_closure_reopens_at' => null],
        ], $storedRows);

        $this->migrateDatabaseSuccessfully($kernel);

        $mapManualClosureRepository = static::getContainer()->get(MapManualClosureRepository::class);
        $this->assertSame('2026-07-01T10:00:00+02:00', $mapManualClosureRepository->findManualClosureByMapName('summer_map')?->startedAt->format('c'));
        $this->assertSame('2026-10-25T02:30:00+01:00', $mapManualClosureRepository->findManualClosureByMapName('summer_map')->reopensAt?->format('c'));
        $this->assertSame('2026-12-12T10:00:00+01:00', $mapManualClosureRepository->findManualClosureByMapName('open_ended_map')?->startedAt->format('c'));
    }

    public function testMigratingDownRestoresTheParisWallTimesAndKeepsTheChildRows(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::LAST_MIGRATION_WITH_CLOSURE_COLUMNS);
        $connection = $this->getDatabaseConnection();
        $this->insertMapWithClosure(1, 'summer_map', "'2026-07-01 08:00:00'", "'2026-12-15 09:30:00'");
        $connection->executeStatement("INSERT INTO time_rule_definition (id, map_definition_id, position, days, mode, time_slots) VALUES (10, 1, 0, '[\"Monday\"]', 'open_all_day', '[]')");

        // A migration that already ran is frozen: a fresh kernel is needed to run it backwards.
        self::ensureKernelShutdown();
        $this->migrateDatabaseSuccessfully(self::bootKernel(), self::MIGRATION_BEFORE_UTC_STORAGE);

        $storedRow = $this->getDatabaseConnection()->fetchAssociative('SELECT name, manual_closure_started_at, manual_closure_reopens_at FROM map_definition');
        $this->assertSame(['name' => 'summer_map', 'manual_closure_started_at' => '2026-07-01 10:00:00', 'manual_closure_reopens_at' => '2026-12-15 10:30:00'], $storedRow);
        $this->assertSame(1, $this->countRows('time_rule_definition'));
    }

    public function testDryRunOnABaseThatPredatesTheClosureColumnsSucceedsAndChangesNothing(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_CLOSURE_COLUMNS);

        $this->migrateDatabaseSuccessfully($kernel, dryRun: true);

        $closureColumnNames = $this->getDatabaseConnection()->fetchFirstColumn("SELECT name FROM pragma_table_info('map_definition') WHERE name LIKE 'manual_closure_%'");
        $this->assertSame([], $closureColumnNames);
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
}
