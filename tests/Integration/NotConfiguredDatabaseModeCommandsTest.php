<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\ConfigurationBackupStore;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ExecutionResult;

class NotConfiguredDatabaseModeCommandsTest extends KernelTestCase
{
    use DeliveryVanMapTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-not-configured-commands-61c4';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMigrationsRunOnAnEmptyBaseWithoutKey(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->removeEncryptionKeyEnvironmentValue();

        $this->migrateDatabaseSuccessfully(self::bootKernel());

        $this->assertSame(0, $this->countRows('map_definition'));
        $this->assertSame(0, $this->countRows('administrator_password'));
        $this->assertFileDoesNotExist($this->getEncryptionKeyFilePath());
    }

    public function testCommandsThatEncryptOrDecryptAreRefusedWithoutKey(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->assertCommandIsSuccessful(self::runCommand('app:backup:create'));
        $backupId = $this->getConfigurationBackupStore()->list()[0]->id;
        $importFilePath = $dataDirectory . '/import.json';
        file_put_contents($importFilePath, json_encode([$this->buildDeliveryVanMap(self::SECRET_API_KEY, 'imported_van')], JSON_THROW_ON_ERROR));
        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        self::bootKernel();

        $exportExecutionResult = self::runCommand('app:configuration:export');
        $importExecutionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);
        $createExecutionResult = self::runCommand('app:backup:create');
        $restoreExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => $backupId]);

        $this->assertRefusedWithoutSecret($exportExecutionResult, 'Export refused: 1 object(s) cannot be decrypted, nothing was written.');
        $this->assertRefusedWithoutSecret($importExecutionResult, sprintf('GEOLOC_ENCRYPTION_KEY is empty. The key file "%s" does not exist either.', $this->getEncryptionKeyFilePath()));
        $this->assertStringContainsString('No map was imported.', $this->flattenText($importExecutionResult->getDisplay()));
        $this->assertRefusedWithoutSecret($createExecutionResult, 'No backup written: 1 object(s) cannot be decrypted.');
        $this->assertRefusedWithoutSecret($restoreExecutionResult, sprintf('Configuration backup "%s" cannot be decrypted', $backupId));
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('name'));
        $this->assertCount(1, $this->getConfigurationBackupStore()->list());
    }

    private function assertRefusedWithoutSecret(ExecutionResult $executionResult, string $expectedMessage): void
    {
        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString($expectedMessage, $this->flattenText($executionResult->getErrorOutput()));
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $executionResult->getDisplay());
    }

    private function getConfigurationBackupStore(): ConfigurationBackupStore
    {
        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);

        return $configurationBackupStore;
    }

    /**
     * The blocks of the console style wrap long lines, which would split a sentence.
     */
    private function flattenText(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }
}
