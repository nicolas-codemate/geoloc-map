<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class SqliteConnectionSettingsTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SCHEMA_MIGRATION_VARIABLE = 'GEOLOC_SCHEMA_MIGRATION';

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        unset($_ENV[self::SCHEMA_MIGRATION_VARIABLE], $_SERVER[self::SCHEMA_MIGRATION_VARIABLE]);
        $this->removeTemporarySqliteDatabase();
    }

    public function testConnectionUsesTheDatabaseFileInTheDataDirectory(): void
    {
        self::bootKernel();

        $this->fetchPragma('journal_mode');

        $this->assertFileExists($this->dataDirectory . '/geoloc-map.sqlite');
    }

    public function testEveryConnectionEnablesWriteAheadLogBusyTimeoutAndForeignKeys(): void
    {
        self::bootKernel();

        $this->assertSame('wal', $this->fetchPragma('journal_mode'));
        $this->assertSame('5000', $this->fetchPragma('busy_timeout'));
        $this->assertSame('1', $this->fetchPragma('foreign_keys'));
    }

    public function testSchemaMigrationFlagLeavesForeignKeysOffAndKeepsBusyTimeout(): void
    {
        self::bootKernel();
        $this->assertSame('1', $this->fetchPragma('foreign_keys'));
        self::ensureKernelShutdown();

        $_ENV[self::SCHEMA_MIGRATION_VARIABLE] = '1';
        $_SERVER[self::SCHEMA_MIGRATION_VARIABLE] = '1';
        self::bootKernel();

        $this->assertSame('0', $this->fetchPragma('foreign_keys'));
        $this->assertSame('5000', $this->fetchPragma('busy_timeout'));
    }

    private function fetchPragma(string $pragmaName): string
    {
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);

        $pragmaValue = $connection->fetchOne('PRAGMA ' . $pragmaName);
        $this->assertIsScalar($pragmaValue);

        return (string) $pragmaValue;
    }
}
