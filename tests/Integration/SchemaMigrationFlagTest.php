<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class SchemaMigrationFlagTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationsRunWithForeignKeysOffAndTheNextKernelWithoutTheFlagTurnsThemOn(): void
    {
        $this->setSchemaMigrationFlag(true);
        $this->createDatabaseSchema(self::bootKernel());

        $this->assertSame('0', $this->fetchForeignKeysPragma());
        $this->assertSame(1, (int) $this->getConnection()->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions'));

        self::ensureKernelShutdown();
        $this->setSchemaMigrationFlag(false);
        self::bootKernel();

        $this->assertSame('1', $this->fetchForeignKeysPragma());
    }

    private function fetchForeignKeysPragma(): string
    {
        $foreignKeysPragma = $this->getConnection()->fetchOne('PRAGMA foreign_keys');
        $this->assertIsScalar($foreignKeysPragma);

        return (string) $foreignKeysPragma;
    }

    private function getConnection(): Connection
    {
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
