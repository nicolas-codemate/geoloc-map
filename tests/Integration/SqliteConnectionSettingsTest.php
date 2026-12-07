<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Event\MigrationsEventArgs;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class SqliteConnectionSettingsTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testConnectionUsesTheDatabaseFileInTheDataDirectory(): void
    {
        self::bootKernel();

        $this->fetchPragma('journal_mode');

        $this->assertFileExists($this->dataDirectory . '/geoloc-map.sqlite');
    }

    public function testEveryConnectionEnablesWriteAheadLogBusyTimeoutForeignKeysAndSecureDelete(): void
    {
        self::bootKernel();

        $this->assertSame('wal', $this->fetchPragma('journal_mode'));
        $this->assertSame('5000', $this->fetchPragma('busy_timeout'));
        $this->assertSame('1', $this->fetchPragma('foreign_keys'));
        $this->assertSame('1', $this->fetchPragma('secure_delete'));
    }

    public function testMigrationsCommandRunsOnTheDefaultConnectionWithForeignKeysOffThenTurnsThemBackOn(): void
    {
        $kernel = self::bootKernel();
        $connectionOfTheMigrations = null;
        $foreignKeysWhileMigrationsRun = null;
        $transactionActiveWhileMigrationsRun = null;
        $this->listenToMigrationsMigrated(function (MigrationsEventArgs $eventArgs) use (&$connectionOfTheMigrations, &$foreignKeysWhileMigrationsRun, &$transactionActiveWhileMigrationsRun): void {
            $connectionOfTheMigrations = $eventArgs->getConnection();
            $transactionActiveWhileMigrationsRun = $connectionOfTheMigrations->isTransactionActive();
            $foreignKeysWhileMigrationsRun = $this->fetchPragma('foreign_keys');
        });

        $this->createDatabaseSchema($kernel);

        $this->assertInstanceOf(Connection::class, $connectionOfTheMigrations);
        $this->assertSame($this->getDatabaseConnection(), $connectionOfTheMigrations);
        $this->assertTrue($transactionActiveWhileMigrationsRun);
        $this->assertSame('0', $foreignKeysWhileMigrationsRun);
        $this->assertSame('1', $this->fetchPragma('foreign_keys'));
        $this->assertSame($this->countMigrationFiles(), $this->countRows('doctrine_migration_versions'));
    }

    private function countMigrationFiles(): int
    {
        $migrationFiles = glob(\dirname(__DIR__, 2).'/src/Migrations/Version*.php');
        $this->assertNotFalse($migrationFiles);
        $this->assertNotEmpty($migrationFiles);

        return \count($migrationFiles);
    }
}
