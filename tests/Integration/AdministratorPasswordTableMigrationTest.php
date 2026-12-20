<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class AdministratorPasswordTableMigrationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_THE_ADMINISTRATOR_PASSWORD_TABLE = 'App\Migrations\Version20261219120000';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase('database');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationCreatesTheTableWithASingleRowKey(): void
    {
        $this->migrateDatabaseSuccessfully(self::bootKernel());
        $this->storeAdministratorPasswordHash('first hash');
        $this->storeAdministratorPasswordHash('second hash');

        $this->assertSame(
            [['id' => 1, 'password_hash' => 'second hash']],
            $this->getDatabaseConnection()->fetchAllAssociative('SELECT id, password_hash FROM administrator_password'),
        );
    }

    public function testMigratingDownDropsTheTableAndKeepsTheMaps(): void
    {
        $this->migrateDatabaseSuccessfully(self::bootKernel());
        $this->storeMapConfigurations([['mapName' => 'delivery_fleet']]);
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        // A migration that already ran is frozen: a fresh kernel is needed to run it backwards.
        self::ensureKernelShutdown();
        $this->migrateDatabaseSuccessfully(self::bootKernel(), self::MIGRATION_BEFORE_THE_ADMINISTRATOR_PASSWORD_TABLE);

        $this->assertFalse($this->getDatabaseConnection()->createSchemaManager()->tablesExist(['administrator_password']));
        $this->assertSame(['delivery_fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testDryRunOnAnEmptyBaseSucceedsAndCreatesNothing(): void
    {
        $this->migrateDatabaseSuccessfully(self::bootKernel(), dryRun: true);

        $this->assertFalse($this->getDatabaseConnection()->createSchemaManager()->tablesExist(['administrator_password']));
    }
}
