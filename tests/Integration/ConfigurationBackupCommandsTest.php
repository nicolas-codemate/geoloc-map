<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationExporter;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ConfigurationBackupCommandsTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-backup-commands-9a4d62';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private string $dataDirectory;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testCreateListAndRestoreRoundTrip(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap();
        $deliveryVanConfiguration = $this->getExporter()->exportAsJson();

        $createExecutionResult = self::runCommand('app:backup:create');

        $this->assertCommandIsSuccessful($createExecutionResult);
        $manualBackupId = $this->getNewestBackup()->id;
        $this->assertStringContainsString('-manual-1maps', $manualBackupId);
        $this->assertStringContainsString(sprintf('Backup %s created.', $manualBackupId), $this->flattenText($createExecutionResult->getDisplay()));

        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $listExecutionResult = self::runCommand('app:backup:list');

        $this->assertCommandIsSuccessful($listExecutionResult);
        $this->assertMatchesRegularExpression(
            sprintf('/%s\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\s+manual\s+1\s+\d+\s/', preg_quote($manualBackupId, '/')),
            $listExecutionResult->getDisplay(),
        );

        $restoreExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandIsSuccessful($restoreExecutionResult);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame($deliveryVanConfiguration, $this->getExporter()->exportAsJson());
        [$restoreBackup, $beforeRestoreBackup] = $this->getStore()->list();
        $this->assertSame(ConfigurationBackupReason::Restore, $restoreBackup->reason);
        $this->assertSame(ConfigurationBackupReason::BeforeRestore, $beforeRestoreBackup->reason);
        $restoreDisplay = $this->flattenText($restoreExecutionResult->getDisplay());
        $this->assertStringContainsString(sprintf('1 map(s) restored from backup %s: the stored configuration is replaced.', $manualBackupId), $restoreDisplay);
        $this->assertStringContainsString(sprintf('The previous configuration is saved as backup %s.', $beforeRestoreBackup->id), $restoreDisplay);

        foreach ([$createExecutionResult, $listExecutionResult, $restoreExecutionResult] as $executionResult) {
            $this->assertTextHoldsNoSecret($executionResult->getDisplay());
        }
    }

    public function testCreatingTwiceWritesOneBackupAndPrintsANote(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap();
        self::runCommand('app:backup:create');
        $firstBackupId = $this->getNewestBackup()->id;

        $executionResult = self::runCommand('app:backup:create');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertCount(1, $this->getStore()->list());
        $this->assertStringContainsString(
            sprintf('The configuration is identical to backup %s: no file written.', $firstBackupId),
            $this->flattenText($executionResult->getDisplay()),
        );
    }

    public function testCreateWithoutAnyMapWritesNothing(): void
    {
        $this->useDatabaseMode();

        $executionResult = self::runCommand('app:backup:create');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame([], $this->getStore()->list());
        $this->assertStringContainsString('The configuration holds no map: no file written.', $this->flattenText($executionResult->getDisplay()));
    }

    public function testCreateIsRefusedWhenAnObjectCannotBeDecrypted(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap();
        $this->alterStoredQueryParameters('Van');

        $executionResult = self::runCommand('app:backup:create');

        $this->assertCommandFailed($executionResult);
        $this->assertSame([], $this->getStore()->list());
        $this->assertStringContainsString(' * carte « delivery_van », objet « Van »', $executionResult->getDisplay());
        $this->assertStringContainsString('No backup written: 1 object(s) cannot be decrypted. Check GEOLOC_ENCRYPTION_KEY.', $this->flattenText($executionResult->getDisplay()));
    }

    public function testListWithoutAnyBackupPrintsANote(): void
    {
        $this->useDatabaseMode();

        $executionResult = self::runCommand('app:backup:list');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString('No backup yet.', $this->flattenText($executionResult->getDisplay()));
    }

    public function testRestoreOverAnUndecryptableObjectNeedsTheWithoutPriorBackupOption(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap();
        self::runCommand('app:backup:create');
        $manualBackupId = $this->getNewestBackup()->id;
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $this->alterStoredQueryParameters('Van');
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $refusedExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandFailed($refusedExecutionResult);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertStringContainsString(' * carte « delivery_van », objet « Van »', $refusedExecutionResult->getDisplay());
        $this->assertStringContainsString(
            'Restore refused: 1 object(s) of the current configuration cannot be decrypted, so it cannot be backed up first. Check GEOLOC_ENCRYPTION_KEY, or run again with --without-prior-backup to lose them.',
            $this->flattenText($refusedExecutionResult->getDisplay()),
        );

        $allowedExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId, '--without-prior-backup' => true]);

        $this->assertCommandIsSuccessful($allowedExecutionResult);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertStringContainsString(self::SECRET_API_KEY, $this->getExporter()->exportAsJson());
        $this->assertStringContainsString(
            'The previous configuration was not backed up (--without-prior-backup): 1 object(s) that could not be decrypted are lost.',
            $this->flattenText($allowedExecutionResult->getDisplay()),
        );
        $this->assertTextHoldsNoSecret($refusedExecutionResult->getDisplay() . $allowedExecutionResult->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forgedBackupIdProvider(): iterable
    {
        yield 'parent directory' => ['../x'];
        yield 'absolute path' => ['/etc/passwd'];
        yield 'valid id followed by a path' => ['20261207T090000.000000Z-manual-1maps/../../geoloc-map'];
        yield 'unknown reason' => ['20261207T090000.000000Z-unknown-1maps'];
        yield 'trailing line feed' => ["20261207T090000.000000Z-manual-1maps\n"];
    }

    #[DataProvider('forgedBackupIdProvider')]
    public function testForgedBackupIdIsRefused(string $forgedBackupId): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap();
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $forgedBackupId]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('does not exist. Nothing was restored.', $this->flattenText($executionResult->getDisplay()));
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([], $this->getStore()->list());
    }

    public function testAlteredBackupIsRefusedAndChangesNothing(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap();
        self::runCommand('app:backup:create');
        $manualBackupId = $this->getNewestBackup()->id;
        $backupFilePath = $this->dataDirectory . '/backups/' . $manualBackupId . '.json.enc';
        $encryptedContents = (string) file_get_contents($backupFilePath);
        $encryptedContents[-1] = chr(ord($encryptedContents[-1]) ^ 0x01);
        file_put_contents($backupFilePath, $encryptedContents);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            sprintf('Configuration backup "%s" cannot be decrypted: it is altered, truncated, or encrypted with another key than GEOLOC_ENCRYPTION_KEY. Nothing was restored.', $manualBackupId),
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertCount(1, $this->getStore()->list());
    }

    public function testBackupEncryptedWithAnotherKeyIsRefusedAndChangesNothing(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap();
        self::runCommand('app:backup:create');
        $manualBackupId = $this->getNewestBackup()->id;
        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $manualBackupId]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            sprintf('Configuration backup "%s" cannot be decrypted: it is altered, truncated, or encrypted with another key than GEOLOC_ENCRYPTION_KEY. Nothing was restored.', $manualBackupId),
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertStringNotContainsString(self::ANOTHER_VALID_ENCRYPTION_KEY, $executionResult->getDisplay());
    }

    public function testBackupRefusedByTheValidationIsListedWithItsErrors(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap();
        $store = $this->getStore();
        $invalidBackup = $store->runExclusively(
            static fn (): ConfigurationBackup => $store->write('[{"mapName": "first_map"}, {"mapName": "<b>second_map</b>", "default_zoom_level": "far"}]', ConfigurationBackupReason::Manual, 2),
        );
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $executionResult = self::runCommand('app:backup:restore', ['backup-id' => $invalidBackup->id]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(' * cartes[1].default_zoom_level', $executionResult->getDisplay());
        $this->assertStringContainsString(sprintf('Backup %s is refused: nothing was restored.', $invalidBackup->id), $this->flattenText($executionResult->getDisplay()));
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertCount(1, $this->getStore()->list());
    }

    public function testJsonModeRefusesTheThreeCommandsWithoutCreatingTheDataDirectory(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($this->dataDirectory);
        self::bootKernel();

        $createExecutionResult = self::runCommand('app:backup:create');
        $listExecutionResult = self::runCommand('app:backup:list');
        $restoreExecutionResult = self::runCommand('app:backup:restore', ['backup-id' => '20261207T090000.000000Z-manual-1maps']);

        $this->assertCommandFailed($createExecutionResult);
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to back up.', $this->flattenText($createExecutionResult->getDisplay()));
        $this->assertCommandFailed($listExecutionResult);
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no backup.', $this->flattenText($listExecutionResult->getDisplay()));
        $this->assertCommandFailed($restoreExecutionResult);
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to restore into.', $this->flattenText($restoreExecutionResult->getDisplay()));
        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    private function useDatabaseMode(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
    }

    private function storeDeliveryVanMap(): void
    {
        $this->storeMapConfigurations([[
            'mapName' => 'delivery_van',
            'objects' => [[
                'name' => 'Van',
                'url' => 'https://api.example.com/van',
                'query_params' => ['api_key' => self::SECRET_API_KEY],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ]],
        ]]);
    }

    private function getNewestBackup(): ConfigurationBackup
    {
        $newestBackup = $this->getStore()->list()[0] ?? null;
        $this->assertNotNull($newestBackup);

        return $newestBackup;
    }

    private function getStore(): ConfigurationBackupStore
    {
        $store = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $store);

        return $store;
    }

    private function getExporter(): MapConfigurationExporter
    {
        $exporter = static::getContainer()->get(MapConfigurationExporter::class);
        $this->assertInstanceOf(MapConfigurationExporter::class, $exporter);

        return $exporter;
    }

    /**
     * The blocks of the console style wrap long lines, which would split a sentence, and start each line of a note with "!".
     */
    private function flattenText(string $text): string
    {
        $textWithoutNoteLineStarts = (string) preg_replace('/^ ! /m', '', $text);

        return (string) preg_replace('/\s+/', ' ', $textWithoutNoteLineStarts);
    }

    private function assertTextHoldsNoSecret(string $text): void
    {
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) preg_replace('/\s+/', '', $text));
    }
}
