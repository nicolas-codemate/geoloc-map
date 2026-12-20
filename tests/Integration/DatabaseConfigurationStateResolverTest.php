<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\DatabaseConfigurationState;
use App\Exception\UnreadableDatabaseException;
use App\Service\DatabaseConfigurationStateResolver;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function validKeyFileContentsProvider(): iterable
    {
        yield 'without line break' => [self::VALID_KEY];
        yield 'with one line break' => [self::VALID_KEY . "\n"];
    }

    #[DataProvider('validKeyFileContentsProvider')]
    public function testValidKeyFileIsAUsableKey(string $validKeyFileContents): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $this->writeEncryptionKeyFile($validKeyFileContents);

        $this->assertTrue($this->bootResolver()->hasUsableEncryptionKey());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedKeyFileContentsProvider(): iterable
    {
        yield '42 characters decoding to 31 bytes' => ['EIrQWNt_V4gzuzXBE2Z-GddNCD9oxmiuOwl1fyMpbA'];
        yield 'two line breaks' => [self::VALID_KEY . "\n\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('malformedKeyFileContentsProvider')]
    public function testMalformedKeyFileIsNoUsableKey(string $malformedKeyFileContents): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $this->writeEncryptionKeyFile($malformedKeyFileContents);

        $this->assertFalse($this->bootResolver()->hasUsableEncryptionKey());
    }

    public function testUnreadableKeyFileIsNoUsableKey(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        mkdir($this->getEncryptionKeyFilePath());

        $this->assertFalse($this->bootResolver()->hasUsableEncryptionKey());
    }

    public function testMissingKeyFileIsNoUsableKey(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();

        $this->assertFalse($this->bootResolver()->hasUsableEncryptionKey());
    }

    public function testKeyFileWrittenAfterAFirstCallIsFoundByTheSameKernel(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $databaseConfigurationStateResolver = $this->bootResolver();
        $this->assertFalse($databaseConfigurationStateResolver->hasUsableEncryptionKey());

        $this->writeEncryptionKeyFile(self::VALID_KEY);

        $this->assertTrue($databaseConfigurationStateResolver->hasUsableEncryptionKey());
    }

    public function testUsableKeyCheckNeverOpensTheBase(): void
    {
        $dataDirectory = $this->useDatabaseModeWithoutKeyVariable();
        $this->writeEncryptionKeyFile(self::VALID_KEY);
        file_put_contents($dataDirectory . '/geoloc-map.sqlite', str_repeat('not a SQLite base ', 300));

        $this->assertTrue($this->bootResolver()->hasUsableEncryptionKey());
    }

    public function testKeyFileAndStoredPasswordHashGiveTheConfiguredState(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $this->writeEncryptionKeyFile(self::VALID_KEY);
        $databaseConfigurationStateResolver = $this->bootResolverOnMigratedBase();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $this->assertSame(DatabaseConfigurationState::Configured, $databaseConfigurationStateResolver->resolve());
    }

    public function testKeyWithoutPasswordHashGivesThePasswordHashMissingState(): void
    {
        $this->useDatabaseModeWithoutKeyVariable();
        $this->writeEncryptionKeyFile(self::VALID_KEY);

        $this->assertSame(DatabaseConfigurationState::PasswordHashMissing, $this->bootResolverOnMigratedBase()->resolve());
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
