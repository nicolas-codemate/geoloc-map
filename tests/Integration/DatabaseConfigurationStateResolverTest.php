<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\DatabaseConfigurationState;
use App\Exception\UnreadableDatabaseException;
use App\Service\DatabaseConfigurationStateResolver;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class DatabaseConfigurationStateResolverTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string VALID_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testKeyFileAndStoredPasswordHashGiveTheConfiguredState(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $this->writeEncryptionKeyFile(self::VALID_KEY);
        $databaseConfigurationStateResolver = $this->bootResolverOnMigratedBase();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $this->assertSame(DatabaseConfigurationState::Configured, $databaseConfigurationStateResolver->resolve());
    }

    public function testKeyFileWithoutPasswordHashGivesThePasswordHashMissingWithKeyFileState(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $this->writeEncryptionKeyFile(self::VALID_KEY);

        $this->assertSame(DatabaseConfigurationState::PasswordHashMissingWithKeyFile, $this->bootResolverOnMigratedBase()->resolve());
    }

    public function testStoredPasswordHashWithoutKeyGivesTheEncryptionKeyMissingState(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $databaseConfigurationStateResolver = $this->bootResolverOnMigratedBase();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $this->assertSame(DatabaseConfigurationState::EncryptionKeyMissing, $databaseConfigurationStateResolver->resolve());
    }

    public function testNoKeyNorPasswordHashWithoutABaseFileGivesTheBothMissingState(): void
    {
        $dataDirectory = $this->useDatabaseModeWithoutKeyVariable();

        $this->assertSame(DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing, $this->bootResolver()->resolve());
        $this->assertFileDoesNotExist($dataDirectory . '/geoloc-map.sqlite');
    }

    public function testMalformedKeyFileAndMalformedStoredPasswordHashCountAsMissing(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $this->writeEncryptionKeyFile('not a key');
        $databaseConfigurationStateResolver = $this->bootResolverOnMigratedBase();
        $this->storeAdministratorPasswordHash('plain-password');

        $this->assertSame(DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing, $databaseConfigurationStateResolver->resolve());
    }

    public function testVariablesWinOverTheKeyFileAndTheStoredPasswordHash(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceEncryptionKeyEnvironmentValue(self::VALID_KEY);
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $this->writeEncryptionKeyFile('not a key');
        $databaseConfigurationStateResolver = $this->bootResolverOnMigratedBase();
        $this->storeAdministratorPasswordHash('plain-password');

        $this->assertSame(DatabaseConfigurationState::Configured, $databaseConfigurationStateResolver->resolve());
    }

    public function testBaseFileThatIsNotASqliteBaseIsReportedByItsPath(): void
    {
        $dataDirectory = $this->useDatabaseModeWithoutKeyVariable();
        $databaseFilePath = $dataDirectory . '/geoloc-map.sqlite';
        file_put_contents($databaseFilePath, str_repeat('not a SQLite base ', 300));
        $databaseConfigurationStateResolver = $this->bootResolver();

        $this->expectException(UnreadableDatabaseException::class);
        $this->expectExceptionMessage(sprintf('The database "%s" cannot be read:', $databaseFilePath));

        $databaseConfigurationStateResolver->resolve();
    }

    private function useDatabaseModeWithoutKeyVariable(): string
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();

        return $dataDirectory;
    }

    private function bootResolverOnMigratedBase(): DatabaseConfigurationStateResolver
    {
        $this->createDatabaseSchema(self::bootKernel());

        return $this->getResolver();
    }

    private function bootResolver(): DatabaseConfigurationStateResolver
    {
        self::bootKernel();

        return $this->getResolver();
    }

    private function getResolver(): DatabaseConfigurationStateResolver
    {
        $databaseConfigurationStateResolver = static::getContainer()->get(DatabaseConfigurationStateResolver::class);
        $this->assertInstanceOf(DatabaseConfigurationStateResolver::class, $databaseConfigurationStateResolver);

        return $databaseConfigurationStateResolver;
    }
}
