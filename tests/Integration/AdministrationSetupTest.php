<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\AdministrationSetupRefusalReason;
use App\Enum\ConfigurationBackupReason;
use App\Enum\DatabaseConfigurationState;
use App\Enum\EncryptionKeySetupRequirement;
use App\Exception\AdministrationSetupRefusedException;
use App\Model\AdministrationSetupRequirements;
use App\Security\AdministratorPasswordHash;
use App\Service\AdministrationSetup;
use App\Service\AdministrationSetupToken;
use App\Service\ConfigurationBackupStore;
use App\Service\ContentEncrypter;
use App\Service\DatabaseConfigurationStateResolver;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Closure;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherAwareInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

class AdministrationSetupTest extends KernelTestCase
{
    use BackupsDirectoryLockHolderTrait;
    use ClockSensitiveTrait;
    use TemporarySqliteDatabaseTrait;

    private const string FIRST_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string SECOND_KEY = 'qsOtqcKsJ16aF-aRxXD7qZ9_1twHxbwf8n6UYbQINXM';

    private const string THIRD_KEY = '8IbvP1zynCdw7f2I9kPv6k0_fdMCzE2CW_Pjum9X5jU';

    private const string NEW_PASSWORD = 'un mot de passe assez long';

    private const string MAP_NAME = 'delivery_van';

    private string $dataDirectory;

    private TestHandler $administrationLogHandler;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testNoKeyNoHashAndNoEncryptedDataAskANewKeyAndThePassword(): void
    {
        $this->bootWithoutKeyOnMigratedBase();

        $this->assertRequirements(EncryptionKeySetupRequirement::GenerateNew, true, $this->getAdministrationSetup()->requirements());
    }

    public function testNoKeyNoHashAndEncryptedQueryParametersAskTheExistingKey(): void
    {
        $this->storeMapWithEncryptedQueryParametersUnderKey(self::FIRST_KEY);
        $this->bootWithoutKey();

        $this->assertRequirements(EncryptionKeySetupRequirement::AskExisting, true, $this->getAdministrationSetup()->requirements());
    }

    public function testHashWithoutKeyAndOnlyABackupFileAskTheExistingKeyAlone(): void
    {
        $this->storeBackupUnderKey(self::FIRST_KEY);
        $this->bootWithoutKey();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $this->assertRequirements(EncryptionKeySetupRequirement::AskExisting, false, $this->getAdministrationSetup()->requirements());
    }

    public function testHashWithoutKeyNorEncryptedDataAskANewKeyAlone(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $this->assertRequirements(EncryptionKeySetupRequirement::GenerateNew, false, $this->getAdministrationSetup()->requirements());
    }

    public function testKeyFileWithoutHashAsksThePasswordAlone(): void
    {
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::FIRST_KEY . "\n");
        $this->createDatabaseSchema(self::bootKernel());

        $this->assertRequirements(EncryptionKeySetupRequirement::NotNeeded, true, $this->getAdministrationSetup()->requirements());
    }

    public function testKeyAndHashCloseTheSetup(): void
    {
        $this->replaceEncryptionKeyEnvironmentValue(self::FIRST_KEY);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $requirements = $this->getAdministrationSetup()->requirements();

        $this->assertTrue($requirements->isClosed());
        $this->assertTrue($requirements->equals(AdministrationSetupRequirements::closed()));
    }

    public function testFullSetupWritesTheKeyFileThenARecognizedHashAndConfiguresTheSameKernel(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $this->assertSame(DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing, $this->getStateResolver()->resolve());
        $setupToken = $this->getAdministrationSetupToken()->generate();

        $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, '203.0.113.7');

        $keyFilePath = $this->getEncryptionKeyFilePath();
        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($keyFilePath));
        $this->assertSame(0o600, fileperms($keyFilePath) & 0o777);
        $storedHash = $this->getAdministratorPasswordHash()->findRecognizedHash();
        $this->assertNotNull($storedHash);
        $this->assertTrue(password_verify(self::NEW_PASSWORD, $storedHash));
        $this->assertSame(DatabaseConfigurationState::Configured, $this->getStateResolver()->resolve());
        $this->assertTrue($administrationSetup->requirements()->isClosed());
        $this->assertTrue($administrationSetup->isEncryptionKeyInUse(self::FIRST_KEY));
        $this->assertSame([], glob($this->dataDirectory . '/.tmp-*'));
        $this->assertFileDoesNotExist($this->dataDirectory . '/' . AdministrationSetupToken::TOKEN_HASH_FILE_NAME);
        $this->assertFalse($this->getAdministrationSetupToken()->isValid($setupToken));

        $contentEncrypter = static::getContainer()->get(ContentEncrypter::class);
        $this->assertInstanceOf(ContentEncrypter::class, $contentEncrypter);
        $this->assertSame('secret', $contentEncrypter->decrypt($contentEncrypter->encrypt('secret', 'geoloc-map/test/v1'), 'geoloc-map/test/v1'));

        $logRecords = $this->administrationLogHandler->getRecords();
        $this->assertCount(1, $logRecords);
        $this->assertSame('Administration configured.', $logRecords[0]->message);
        $this->assertSame(['client_ip' => '203.0.113.7'], $logRecords[0]->context);
        $this->assertLogsHoldNoSecret([self::FIRST_KEY, self::NEW_PASSWORD, $storedHash]);
    }

    public function testFailingKeyWriteStoresNoHash(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        mkdir($this->getEncryptionKeyFilePath());
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $this->assertRequirements(EncryptionKeySetupRequirement::GenerateNew, true, $requirements);

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::NothingWritten,
            static fn () => $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, null),
        );

        $this->assertSame(0, $this->countRows('administrator_password'));
        $this->assertDirectoryExists($this->getEncryptionKeyFilePath());
        $this->assertSame([], glob($this->dataDirectory . '/.tmp-*'));
        $this->assertLogsHoldNoSecret([self::FIRST_KEY, self::NEW_PASSWORD]);
    }

    public function testKeyFileThatHoldsNoUsableKeyIsNeitherOfferedANewKeyNorReplaced(): void
    {
        $this->writeEncryptionKeyFile("not a key\n");
        $this->bootWithoutKeyOnMigratedBase();
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $this->assertRequirements(EncryptionKeySetupRequirement::UnusableKeyFile, true, $requirements);

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::UnusableEncryptionKeyFile,
            static fn () => $administrationSetup->complete($requirements, null, self::NEW_PASSWORD, null),
        );

        $this->assertSame("not a key\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(0, $this->countRows('administrator_password'));
        $this->assertSame([], glob($this->dataDirectory . '/.tmp-*'));
    }

    public function testKeyFileLinkThatAppearedSinceThePageWasShownIsNotReplaced(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $this->assertRequirements(EncryptionKeySetupRequirement::GenerateNew, true, $requirements);
        $keyFilePath = $this->getEncryptionKeyFilePath();
        symlink($this->dataDirectory . '/missing-key-file', $keyFilePath);

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::RequirementsChanged,
            static fn () => $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, null),
        );

        $this->assertTrue(is_link($keyFilePath));
        $this->assertFileDoesNotExist($this->dataDirectory . '/missing-key-file');
        $this->assertSame(0, $this->countRows('administrator_password'));
        $this->assertRequirements(EncryptionKeySetupRequirement::UnusableKeyFile, true, $administrationSetup->requirements());
    }

    public function testKeyFileWrittenByAnotherProcessDuringTheSetupIsNotReplaced(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        static::getContainer()->set('security.password_hasher_factory', $this->createPasswordHasherFactoryThatFirstRuns(
            fn () => $this->writeEncryptionKeyFile(self::SECOND_KEY . "\n"),
        ));
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $this->assertRequirements(EncryptionKeySetupRequirement::GenerateNew, true, $requirements);

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::NothingWritten,
            static fn () => $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, null),
        );

        $this->assertSame(self::SECOND_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(0, $this->countRows('administrator_password'));
        $this->assertSame([], glob($this->dataDirectory . '/.tmp-*'));
    }

    public function testPasswordHashStoredSinceThePageWasShownRefusesTheSetup(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $this->assertRequirements(EncryptionKeySetupRequirement::GenerateNew, true, $requirements);
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::RequirementsChanged,
            static fn () => $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, null),
        );

        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());
        $this->assertRequirements(EncryptionKeySetupRequirement::GenerateNew, false, $administrationSetup->requirements());
    }

    public function testKeyFromTheVariableIsNeverWrittenToAFile(): void
    {
        $this->replaceEncryptionKeyEnvironmentValue(self::FIRST_KEY);
        $this->createDatabaseSchema(self::bootKernel());
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();

        $administrationSetup->complete($requirements, null, self::NEW_PASSWORD, null);

        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());
        $this->assertSame(DatabaseConfigurationState::Configured, $this->getStateResolver()->resolve());
    }

    public function testExistingKeyFileIsNeverOverwritten(): void
    {
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::FIRST_KEY);
        $this->createDatabaseSchema(self::bootKernel());
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();

        try {
            $administrationSetup->complete($requirements, self::SECOND_KEY, self::NEW_PASSWORD, null);
            $this->fail('A key given while the setup asks none must be refused.');
        } catch (LogicException) {
        }

        $administrationSetup->complete($requirements, null, self::NEW_PASSWORD, null);

        $this->assertSame(self::FIRST_KEY, file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(DatabaseConfigurationState::Configured, $this->getStateResolver()->resolve());
    }

    public function testWrongExistingKeyWritesNothingAndTheRightOneIsWritten(): void
    {
        $this->storeMapWithEncryptedQueryParametersUnderKey(self::FIRST_KEY);
        $this->bootWithoutKey();
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();

        $refusedException = $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::EncryptionKeyDoesNotDecryptStoredData,
            static fn () => $administrationSetup->complete($requirements, self::SECOND_KEY, self::NEW_PASSWORD, null),
        );
        $this->assertSame('Cette clé ne déchiffre pas les données déjà enregistrées.', $refusedException->getMessage());
        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());
        $this->assertSame(0, $this->countRows('administrator_password'));

        $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, null);

        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(DatabaseConfigurationState::Configured, $this->getStateResolver()->resolve());
    }

    public function testOneAlteredQueryParametersValueRefusesTheRightKey(): void
    {
        $this->storeMapWithEncryptedQueryParametersUnderKey(self::FIRST_KEY, ['Van', 'Truck']);
        $this->bootWithoutKey();
        $this->alterStoredQueryParameters('Truck');
        $administrationSetup = $this->getAdministrationSetup();

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::EncryptionKeyDoesNotDecryptStoredData,
            static fn () => $administrationSetup->complete($administrationSetup->requirements(), self::FIRST_KEY, self::NEW_PASSWORD, null),
        );
    }

    public function testBackupsOfTwoSuccessiveKeysAcceptEitherKeyAndRefuseAThirdOne(): void
    {
        $this->storeBackupUnderKey(self::FIRST_KEY);
        $this->storeBackupUnderKey(self::SECOND_KEY);
        $this->bootWithoutKey();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $this->assertRequirements(EncryptionKeySetupRequirement::AskExisting, false, $requirements);

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::EncryptionKeyDoesNotDecryptStoredData,
            static fn () => $administrationSetup->complete($requirements, self::THIRD_KEY, null, null),
        );

        $administrationSetup->complete($requirements, self::FIRST_KEY, null, null);

        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame(DatabaseConfigurationState::Configured, $this->getStateResolver()->resolve());
    }

    public function testObjectsWithoutQueryParametersNextToABackupRefuseAKeyThatDecryptsNoBackup(): void
    {
        $this->storeBackupUnderKey(self::FIRST_KEY);
        $this->storeMapConfigurations([['mapName' => self::MAP_NAME, 'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van']]]]);
        $this->bootWithoutKey();
        $this->storeAdministratorPasswordHash(self::hashAdminPassword());
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $this->assertRequirements(EncryptionKeySetupRequirement::AskExisting, false, $requirements);

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::EncryptionKeyDoesNotDecryptStoredData,
            static fn () => $administrationSetup->complete($requirements, self::THIRD_KEY, null, null),
        );
        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());

        $administrationSetup->complete($requirements, self::FIRST_KEY, null, null);

        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
    }

    public function testSecondCompletionWithTheSameRequirementsIsRefused(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, null);
        $storedHash = $this->getAdministratorPasswordHash()->findRecognizedHash();

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::RequirementsChanged,
            static fn () => $administrationSetup->complete($requirements, self::SECOND_KEY, 'un autre mot de passe long', null),
        );

        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertSame($storedHash, $this->getAdministratorPasswordHash()->findRecognizedHash());
    }

    public function testMalformedKeyIsRefusedAndNothingIsWritten(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();

        foreach (['not a key', substr(self::FIRST_KEY, 0, -1), self::FIRST_KEY . 'A', ''] as $malformedKey) {
            $this->assertRefusedBecause(
                AdministrationSetupRefusalReason::InvalidEncryptionKey,
                static fn () => $administrationSetup->complete($requirements, $malformedKey, self::NEW_PASSWORD, null),
            );
        }

        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());
        $this->assertSame(0, $this->countRows('administrator_password'));
    }

    public function testFailingHashInsertKeepsTheKeyFileAndThenAsksThePasswordAlone(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        $this->getDatabaseConnection()->executeStatement('DROP TABLE administrator_password');
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $setupToken = $this->getAdministrationSetupToken()->generate();

        $this->assertRefusedBecause(
            AdministrationSetupRefusalReason::OnlyEncryptionKeyWritten,
            static fn () => $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, null),
        );

        $this->assertSame(self::FIRST_KEY . "\n", file_get_contents($this->getEncryptionKeyFilePath()));
        $this->assertRequirements(EncryptionKeySetupRequirement::NotNeeded, true, $administrationSetup->requirements());
        $this->assertTrue($administrationSetup->isEncryptionKeyInUse(self::FIRST_KEY));
        $this->assertFalse($administrationSetup->isEncryptionKeyInUse(self::SECOND_KEY));
        $this->assertTrue($this->getAdministrationSetupToken()->isValid($setupToken));
        $this->assertLogsHoldNoSecret([self::FIRST_KEY, self::NEW_PASSWORD]);
    }

    public function testNoKeyIsInUseBeforeTheSetup(): void
    {
        $this->bootWithoutKeyOnMigratedBase();

        $this->assertFalse($this->getAdministrationSetup()->isEncryptionKeyInUse(self::FIRST_KEY));
    }

    public function testSetupLockHeldByAnotherProcessRefusesAfterTheWait(): void
    {
        $this->bootWithoutKeyOnMigratedBase();
        self::mockTime();
        $administrationSetup = $this->getAdministrationSetup();
        $requirements = $administrationSetup->requirements();
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->dataDirectory, 'administration-setup');

        try {
            $this->assertRefusedBecause(
                AdministrationSetupRefusalReason::AnotherSetupInProgress,
                static fn () => $administrationSetup->complete($requirements, self::FIRST_KEY, self::NEW_PASSWORD, null),
            );
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());
    }

    private function bootWithoutKeyOnMigratedBase(): void
    {
        $this->removeEncryptionKeyEnvironmentValue();
        $this->createDatabaseSchema(self::bootKernel());
        $this->listenToAdministrationLogs();
    }

    private function bootWithoutKey(): void
    {
        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        self::bootKernel();
        $this->listenToAdministrationLogs();
    }

    /**
     * @param list<string> $geolocatedObjectNames
     */
    private function storeMapWithEncryptedQueryParametersUnderKey(string $encryptionKey, array $geolocatedObjectNames = ['Van']): void
    {
        $this->replaceEncryptionKeyEnvironmentValue($encryptionKey);
        $this->createDatabaseSchema(self::bootKernel());

        $geolocatedObjects = [];
        foreach ($geolocatedObjectNames as $geolocatedObjectName) {
            $geolocatedObjects[] = ['name' => $geolocatedObjectName, 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => 'secret-api-key-4f9c2b']];
        }
        $this->storeMapConfigurations([['mapName' => self::MAP_NAME, 'objects' => $geolocatedObjects]]);
    }

    private function storeBackupUnderKey(string $encryptionKey): void
    {
        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue($encryptionKey);
        $this->createDatabaseSchema(self::bootKernel());

        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);
        $configurationBackupStore->runExclusively(static fn () => $configurationBackupStore->write('[]', ConfigurationBackupReason::Manual, 0));
    }

    /**
     * Hashing the password happens between the check of the requirements and the write of the key file: the given
     * callback plays another process that writes the key file there without taking the setup lock.
     *
     * @param Closure(): mixed $runBeforeHashing
     */
    private function createPasswordHasherFactoryThatFirstRuns(Closure $runBeforeHashing): PasswordHasherFactoryInterface
    {
        return new class ($runBeforeHashing) implements PasswordHasherFactoryInterface {
            public function __construct(private readonly Closure $runBeforeHashing)
            {
            }

            public function getPasswordHasher(string|PasswordAuthenticatedUserInterface|PasswordHasherAwareInterface $user): PasswordHasherInterface
            {
                ($this->runBeforeHashing)();

                return new NativePasswordHasher(cost: 4);
            }
        };
    }

    private function listenToAdministrationLogs(): void
    {
        $administrationLogger = static::getContainer()->get('monolog.logger.admin_authentication');
        $this->assertInstanceOf(Logger::class, $administrationLogger);
        $this->administrationLogHandler = new TestHandler();
        $administrationLogger->pushHandler($this->administrationLogHandler);
    }

    /**
     * @param callable(): void $completion
     */
    private function assertRefusedBecause(AdministrationSetupRefusalReason $expectedReason, callable $completion): AdministrationSetupRefusedException
    {
        try {
            $completion();
        } catch (AdministrationSetupRefusedException $refusedException) {
            $this->assertSame($expectedReason, $refusedException->reason);

            return $refusedException;
        }

        $this->fail(sprintf('The setup was expected to be refused with %s.', $expectedReason->name));
    }

    /**
     * @param list<string> $secrets
     */
    private function assertLogsHoldNoSecret(array $secrets): void
    {
        $serializedLogRecords = serialize(array_map(
            static fn ($logRecord): array => [$logRecord->message, $logRecord->context, $logRecord->extra],
            $this->administrationLogHandler->getRecords(),
        ));

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $serializedLogRecords);
        }
    }

    private function assertRequirements(EncryptionKeySetupRequirement $expectedEncryptionKeyRequirement, bool $expectedAsksPassword, AdministrationSetupRequirements $requirements): void
    {
        $this->assertSame($expectedEncryptionKeyRequirement, $requirements->encryptionKeyRequirement);
        $this->assertSame($expectedAsksPassword, $requirements->asksPassword);
        $this->assertFalse($requirements->isClosed());
    }

    private function getAdministrationSetup(): AdministrationSetup
    {
        $administrationSetup = static::getContainer()->get(AdministrationSetup::class);
        $this->assertInstanceOf(AdministrationSetup::class, $administrationSetup);

        return $administrationSetup;
    }

    private function getAdministrationSetupToken(): AdministrationSetupToken
    {
        $administrationSetupToken = static::getContainer()->get(AdministrationSetupToken::class);
        $this->assertInstanceOf(AdministrationSetupToken::class, $administrationSetupToken);

        return $administrationSetupToken;
    }

    private function getStateResolver(): DatabaseConfigurationStateResolver
    {
        $databaseConfigurationStateResolver = static::getContainer()->get(DatabaseConfigurationStateResolver::class);
        $this->assertInstanceOf(DatabaseConfigurationStateResolver::class, $databaseConfigurationStateResolver);

        return $databaseConfigurationStateResolver;
    }

    private function getAdministratorPasswordHash(): AdministratorPasswordHash
    {
        $administratorPasswordHash = static::getContainer()->get(AdministratorPasswordHash::class);
        $this->assertInstanceOf(AdministratorPasswordHash::class, $administratorPasswordHash);

        return $administratorPasswordHash;
    }
}
