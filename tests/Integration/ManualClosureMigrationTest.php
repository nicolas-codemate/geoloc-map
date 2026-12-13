<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ManualClosureMigrationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_MANUAL_CLOSURE = 'App\Migrations\Version20261208120000';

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

    public function testMigrationKeepsEveryMapAndLeavesItsClosureEmpty(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::MIGRATION_BEFORE_MANUAL_CLOSURE);
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at) VALUES (1, 'first_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00')");

        $this->migrateDatabaseSuccessfully($kernel, self::LAST_MIGRATION_WITH_CLOSURE_COLUMNS);

        $storedRow = $connection->fetchAssociative('SELECT name, manual_closure_started_at, manual_closure_reopens_at FROM map_definition');
        $this->assertSame(['name' => 'first_map', 'manual_closure_started_at' => null, 'manual_closure_reopens_at' => null], $storedRow);
    }

    public function testMigratingDownKeepsEveryMapItsChildRowsAndItsTimeRulesVersion(): void
    {
        $kernel = self::bootKernel();
        $this->migrateDatabaseSuccessfully($kernel, self::LAST_MIGRATION_WITH_CLOSURE_COLUMNS);
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at, time_rules_version, manual_closure_started_at, manual_closure_reopens_at) VALUES (1, 'first_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00', 3, '2026-12-12 10:00:00', NULL)");
        $connection->executeStatement("INSERT INTO time_rule_definition (id, map_definition_id, position, days, mode, time_slots) VALUES (10, 1, 0, '[\"Monday\"]', 'open_all_day', '[]')");

        // A migration that already ran is frozen: a fresh kernel is needed to run it backwards.
        self::ensureKernelShutdown();
        $this->migrateDatabaseSuccessfully(self::bootKernel(), self::MIGRATION_BEFORE_MANUAL_CLOSURE);
        $connection = $this->getDatabaseConnection();

        $this->assertSame(['id' => 1, 'name' => 'first_map', 'time_rules_version' => 3], array_map(
            static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value,
            $connection->fetchAssociative('SELECT id, name, time_rules_version FROM map_definition'),
        ));
        $this->assertSame(1, $this->countRows('time_rule_definition'));
        $this->assertFalse(array_key_exists('manual_closure_started_at', $connection->fetchAssociative('SELECT * FROM map_definition')));
    }
}
