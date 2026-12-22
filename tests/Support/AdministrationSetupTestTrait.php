<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Enum\ConfigurationBackupReason;
use App\Service\AdministrationSetupToken;
use App\Service\ConfigurationBackupStore;
use App\Service\DatabaseConfigurationStateResolver;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * For test cases that use TemporarySqliteDatabaseTrait.
 */
trait AdministrationSetupTestTrait
{
    private TestHandler $administrationLogHandler;

    private function bootWithoutKeyOnMigratedBase(): void
    {
        $this->removeEncryptionKeyEnvironmentValue();
        $this->createDatabaseSchema(self::bootKernel());
        $this->listenToAdministrationLogs();
    }

    private function listenToAdministrationLogs(): void
    {
        $administrationLogger = static::getContainer()->get('monolog.logger.admin_authentication');
        $this->assertInstanceOf(Logger::class, $administrationLogger);
        $this->administrationLogHandler = new TestHandler();
        $administrationLogger->pushHandler($this->administrationLogHandler);
    }

    /**
     * Call it once the kernel runs without GEOLOC_ENCRYPTION_KEY: the key reaches the backup through the key file, removed afterwards.
     */
    private function storeBackupUnderKey(string $encryptionKey): void
    {
        $this->writeEncryptionKeyFile($encryptionKey . "\n");

        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);
        $configurationBackupStore->runExclusively(static fn () => $configurationBackupStore->write('[]', ConfigurationBackupReason::Manual, 0));

        $this->removeEncryptionKeyFile();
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

    /**
     * Call it before anything reads the setup token: the container refuses to replace a service in use.
     */
    private function makeSetupTokenFileImpossibleToDelete(): void
    {
        $filesystemThatDeletesNothing = new class () extends Filesystem {
            public function remove(string|iterable $files): void
            {
                throw new IOException('Failed to remove file "/app/var/data/setup-token.sha256": Permission denied.');
            }
        };
        $geolocDataDirectory = new GeolocDataDirectory($this->getTemporarySqliteDirectory());
        static::getContainer()->set(AdministrationSetupToken::class, new AdministrationSetupToken(
            new OwnerOnlyFileWriter(new Filesystem()),
            $filesystemThatDeletesNothing,
            static fn (): GeolocDataDirectory => $geolocDataDirectory,
        ));
    }

    private function getAdministrationSetupToken(): AdministrationSetupToken
    {
        $administrationSetupToken = static::getContainer()->get(AdministrationSetupToken::class);
        $this->assertInstanceOf(AdministrationSetupToken::class, $administrationSetupToken);

        return $administrationSetupToken;
    }

    private function getSetupTokenHashFilePath(): string
    {
        return $this->getTemporarySqliteDirectory() . '/' . AdministrationSetupToken::TOKEN_HASH_FILE_NAME;
    }

    private function getStateResolver(): DatabaseConfigurationStateResolver
    {
        $databaseConfigurationStateResolver = static::getContainer()->get(DatabaseConfigurationStateResolver::class);
        $this->assertInstanceOf(DatabaseConfigurationStateResolver::class, $databaseConfigurationStateResolver);

        return $databaseConfigurationStateResolver;
    }
}
