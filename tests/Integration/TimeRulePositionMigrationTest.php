<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;

class TimeRulePositionMigrationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_UNIQUE_POSITIONS = 'App\Migrations\Version20261207180050';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationRenumbersDuplicatedPositionsPerMapAndKeepsEveryRule(): void
    {
        $kernel = self::bootKernel();
        $this->runMigrationsCommand($kernel, self::MIGRATION_BEFORE_UNIQUE_POSITIONS);
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at) VALUES (1, 'first_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00'), (2, 'second_map', 48.85, 2.35, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00')");
        $connection->executeStatement("INSERT INTO time_rule_definition (id, map_definition_id, position, days, mode, time_slots) VALUES (10, 1, 0, '[\"Monday\"]', 'open_all_day', '[]'), (11, 1, 0, '[\"Tuesday\"]', 'open_all_day', '[]'), (12, 1, 1, '[\"Wednesday\"]', 'open_all_day', '[]'), (13, 2, 0, '[\"Thursday\"]', 'open_all_day', '[]'), (14, 2, 1, '[\"Friday\"]', 'open_all_day', '[]')");

        $this->runMigrationsCommand($kernel, 'latest');

        $this->assertSame(
            [['id' => 10, 'position' => 0], ['id' => 11, 'position' => 1], ['id' => 12, 'position' => 2], ['id' => 13, 'position' => 0], ['id' => 14, 'position' => 1]],
            array_map(
                static fn (array $row): array => ['id' => (int) $row['id'], 'position' => (int) $row['position']],
                $connection->fetchAllAssociative('SELECT id, position FROM time_rule_definition ORDER BY map_definition_id, position'),
            ),
        );
        $this->assertSame(['1', '1'], array_map(strval(...), $connection->fetchFirstColumn('SELECT time_rules_version FROM map_definition ORDER BY id')));
    }

    private function runMigrationsCommand(KernelInterface $kernel, string $targetVersion): void
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);

        $migrationOutput = new BufferedOutput();
        $exitCode = $application->run(
            new ArrayInput(['command' => 'doctrine:migrations:migrate', 'version' => $targetVersion, '--no-interaction' => true]),
            $migrationOutput,
        );

        $this->assertSame(0, $exitCode, $migrationOutput->fetch());
    }
}
