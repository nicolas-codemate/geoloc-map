<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Repository\AdministratorPasswordRepository;
use App\Security\AdministratorPasswordHash;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class AdministratorPasswordRepositoryTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MIGRATION_BEFORE_THE_ADMINISTRATOR_PASSWORD_TABLE = 'App\Migrations\Version20261219120000';

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
    }

    public function testMissingDataDirectoryGivesNoStoredHashAndIsNotCreated(): void
    {
        rmdir($this->dataDirectory);
        self::bootKernel();

        $this->assertNull($this->getService(AdministratorPasswordRepository::class)->findStoredPasswordHash());
        $this->getService(AdministratorPasswordHash::class)->assertIsAbsentOrRecognized();

        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    public function testMissingBaseFileGivesNoStoredHashAndIsNotCreated(): void
    {
        self::bootKernel();

        $this->assertNull($this->getService(AdministratorPasswordRepository::class)->findStoredPasswordHash());
        $this->getService(AdministratorPasswordHash::class)->assertIsAbsentOrRecognized();

        $this->assertSame([], array_values(array_diff((array) scandir($this->dataDirectory), ['.', '..'])));
    }

    public function testBaseWithoutTheTableGivesNoStoredHash(): void
    {
        $this->migrateDatabaseSuccessfully(self::bootKernel(), self::MIGRATION_BEFORE_THE_ADMINISTRATOR_PASSWORD_TABLE);

        $this->assertNull($this->getService(AdministratorPasswordRepository::class)->findStoredPasswordHash());
        $this->assertFalse($this->getDatabaseConnection()->createSchemaManager()->tablesExist(['administrator_password']));
    }

    public function testEmptyTableGivesNoStoredHash(): void
    {
        $this->createDatabaseSchema(self::bootKernel());

        $this->assertNull($this->getService(AdministratorPasswordRepository::class)->findStoredPasswordHash());
    }

    public function testStoredHashIsRead(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $storedHash = self::hashAdminPassword();
        $this->storeAdministratorPasswordHash($storedHash);

        $this->assertSame($storedHash, $this->getService(AdministratorPasswordRepository::class)->findStoredPasswordHash());
    }

    public function testHashStoredAfterAFirstReadIsFoundByTheSameKernel(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $administratorPasswordHash = $this->getService(AdministratorPasswordHash::class);
        $this->assertNull($administratorPasswordHash->findHash());

        $storedHash = self::hashAdminPassword();
        $this->storeAdministratorPasswordHash($storedHash);

        $this->assertSame($storedHash, $administratorPasswordHash->findHash()?->hash);
    }

    public function testInsertedHashIsReadAndNeverReplacedByASecondInsert(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $insertedHash = self::hashAdminPassword();
        $this->getService(AdministratorPasswordRepository::class)->insertPasswordHash($insertedHash);

        try {
            $this->getService(AdministratorPasswordRepository::class)->insertPasswordHash(self::hashAdminPassword());
            $this->fail('A second insert must be refused.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->assertSame($insertedHash, $this->getService(AdministratorPasswordRepository::class)->findStoredPasswordHash());
        $this->assertSame(1, $this->countRows('administrator_password'));
    }
}
