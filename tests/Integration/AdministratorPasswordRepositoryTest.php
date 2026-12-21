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

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMissingDataDirectoryGivesNoStoredHashAndIsNotCreated(): void
    {
        rmdir($this->dataDirectory);
        self::bootKernel();

        $this->assertNull($this->getRepository()->findStoredPasswordHash());
        $this->getAdministratorPasswordHash()->assertIsAbsentOrRecognized();

        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    public function testMissingBaseFileGivesNoStoredHashAndIsNotCreated(): void
    {
        self::bootKernel();

        $this->assertNull($this->getRepository()->findStoredPasswordHash());
        $this->getAdministratorPasswordHash()->assertIsAbsentOrRecognized();

        $this->assertSame([], array_values(array_diff((array) scandir($this->dataDirectory), ['.', '..'])));
    }

    public function testBaseWithoutTheTableGivesNoStoredHash(): void
    {
        $this->migrateDatabaseSuccessfully(self::bootKernel(), self::MIGRATION_BEFORE_THE_ADMINISTRATOR_PASSWORD_TABLE);

        $this->assertNull($this->getRepository()->findStoredPasswordHash());
        $this->assertFalse($this->getDatabaseConnection()->createSchemaManager()->tablesExist(['administrator_password']));
    }

    public function testEmptyTableGivesNoStoredHash(): void
    {
        $this->createDatabaseSchema(self::bootKernel());

        $this->assertNull($this->getRepository()->findStoredPasswordHash());
    }

    public function testStoredHashIsRead(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $storedHash = self::hashAdminPassword();
        $this->storeAdministratorPasswordHash($storedHash);

        $this->assertSame($storedHash, $this->getRepository()->findStoredPasswordHash());
    }

    public function testHashStoredAfterAFirstReadIsFoundByTheSameKernel(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $administratorPasswordHash = $this->getAdministratorPasswordHash();
        $this->assertNull($administratorPasswordHash->findHash());

        $storedHash = self::hashAdminPassword();
        $this->storeAdministratorPasswordHash($storedHash);

        $this->assertSame($storedHash, $administratorPasswordHash->findHash()?->hash);
    }

    public function testInsertedHashIsReadAndNeverReplacedByASecondInsert(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $insertedHash = self::hashAdminPassword();
        $this->getRepository()->insertPasswordHash($insertedHash);

        try {
            $this->getRepository()->insertPasswordHash(self::hashAdminPassword());
            $this->fail('A second insert must be refused.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->assertSame($insertedHash, $this->getRepository()->findStoredPasswordHash());
        $this->assertSame(1, $this->countRows('administrator_password'));
    }

    private function getRepository(): AdministratorPasswordRepository
    {
        $repository = static::getContainer()->get(AdministratorPasswordRepository::class);
        $this->assertInstanceOf(AdministratorPasswordRepository::class, $repository);

        return $repository;
    }

    private function getAdministratorPasswordHash(): AdministratorPasswordHash
    {
        $administratorPasswordHash = static::getContainer()->get(AdministratorPasswordHash::class);
        $this->assertInstanceOf(AdministratorPasswordHash::class, $administratorPasswordHash);

        return $administratorPasswordHash;
    }
}
