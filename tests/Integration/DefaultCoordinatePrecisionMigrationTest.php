<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;

class DefaultCoordinatePrecisionMigrationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_COORDINATE_ROUNDING = 'App\Migrations\Version20261208090000';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationRoundsStoredCoordinatesToSevenDecimalsAndLeavesOtherMapsAndUpdatedAtAlone(): void
    {
        $kernel = self::bootKernel();
        $this->runMigrationsCommand($kernel, self::MIGRATION_BEFORE_COORDINATE_ROUNDING);
        $connection = $this->getDatabaseConnection();
        $connection->executeStatement("INSERT INTO map_definition (id, name, default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message, created_at, updated_at) VALUES (1, 'precise_map', 48.123456789, 2.987654321, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00'), (2, 'short_map', 48.8575, 2.3514, 12, 5000, NULL, '2026-12-06 10:00:00', '2026-12-06 10:00:00')");

        $this->runMigrationsCommand($kernel, 'latest');

        $storedRows = $connection->fetchAllAssociative('SELECT id, default_latitude, default_longitude, updated_at FROM map_definition ORDER BY id');
        $this->assertSame(
            [
                ['id' => 1, 'default_latitude' => 48.1234568, 'default_longitude' => 2.9876543, 'updated_at' => '2026-12-06 10:00:00'],
                ['id' => 2, 'default_latitude' => 48.8575, 'default_longitude' => 2.3514, 'updated_at' => '2026-12-06 10:00:00'],
            ],
            array_map(
                static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'default_latitude' => (float) $row['default_latitude'],
                    'default_longitude' => (float) $row['default_longitude'],
                    'updated_at' => $row['updated_at'],
                ],
                $storedRows,
            ),
        );
    }

    public function testDryRunOnAnEmptyDatabaseSucceedsWithoutCreatingTheMapTable(): void
    {
        $kernel = self::bootKernel();

        $this->runMigrationsCommand($kernel, 'latest', dryRun: true);

        $this->assertFalse($this->getDatabaseConnection()->createSchemaManager()->tablesExist(['map_definition']));
    }

    private function runMigrationsCommand(KernelInterface $kernel, string $targetVersion, bool $dryRun = false): void
    {
        $application = new Application($kernel);
        $application->setAutoExit(false);

        $migrationOutput = new BufferedOutput();
        $exitCode = $application->run(
            new ArrayInput(['command' => 'doctrine:migrations:migrate', 'version' => $targetVersion, '--no-interaction' => true, '--dry-run' => $dryRun]),
            $migrationOutput,
        );

        $this->assertSame(0, $exitCode, $migrationOutput->fetch());
    }
}
