<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Form\ConfigurationImportType;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationExporter;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ExecutionResult;
use Symfony\Component\ErrorHandler\BufferingLogger;

class MapConfigurationCommandsTest extends KernelTestCase
{
    use DeliveryVanMapTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-commands-5b7e20';

    private const string CUSTOM_MESSAGE_HOLDING_TAGS = 'Fermé <info>voir</info> C:\\<dossier>';

    private const string QUERY_PARAMETER_HOLDING_TAGS = 'ab</>cd<fg=red>ef';

    private const string FILE_NAME_HOLDING_A_TAG = '<fg=red>configuration.json';

    private const string OBJECT_NAME_HOLDING_A_TAG = 'Van <fg=red>A';

    private string $dataDirectory;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testExportPrintsOnlyTheJsonOfTheStoredMapsOnStandardOutput(): void
    {
        $this->useDatabaseMode();
        $fixtureMapConfigurations = $this->readProjectJsonFile('tests/Fixtures/geoloc_test.json');
        $this->storeMapConfigurations($fixtureMapConfigurations);

        $executionResult = self::runCommand('app:configuration:export');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame($fixtureMapConfigurations, json_decode($executionResult->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('query parameters (API keys) in clear', $this->flattenText($executionResult->getErrorOutput()));
    }

    public function testExportOnStandardOutputKeepsValuesHoldingConsoleTagsAsStored(): void
    {
        $this->useDatabaseMode();
        $this->storeMapConfigurations([[
            'mapName' => 'delivery_van',
            'custom_message' => self::CUSTOM_MESSAGE_HOLDING_TAGS,
            'objects' => [[
                'name' => 'Van',
                'url' => 'https://api.example.com/van',
                'query_params' => ['api_key' => self::QUERY_PARAMETER_HOLDING_TAGS],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ]],
        ]]);
        $expectedExport = $this->getMapConfigurationExporter()->exportAsJson();

        foreach ([OutputInterface::VERBOSITY_NORMAL, OutputInterface::VERBOSITY_QUIET] as $verbosity) {
            $executionResult = self::runCommand('app:configuration:export', verbosity: $verbosity);

            $this->assertCommandIsSuccessful($executionResult);
            $this->assertSame($expectedExport, $executionResult->getOutput());

            $exportedMapConfigurations = json_decode($executionResult->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(self::CUSTOM_MESSAGE_HOLDING_TAGS, $exportedMapConfigurations[0]['custom_message']);
            $this->assertSame(self::QUERY_PARAMETER_HOLDING_TAGS, $exportedMapConfigurations[0]['objects'][0]['query_params']['api_key']);
        }
    }

    public function testExportToAFileWritesItReadableByItsOwnerOnly(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $exportFilePath = $this->dataDirectory . '/export.json';

        $executionResult = self::runCommand('app:configuration:export', ['file-path' => $exportFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(0o600, fileperms($exportFilePath) & 0o777);
        $this->assertSame($this->getMapConfigurationExporter()->exportAsJson(), file_get_contents($exportFilePath));
        $this->assertStringContainsString(sprintf('Configuration exported to %s.', $exportFilePath), $this->flattenText($executionResult->getDisplay()));
        $this->assertStringContainsString('query parameters (API keys) in clear', $this->flattenText($executionResult->getErrorOutput()));
        $this->assertTextHoldsNoSecret($executionResult->getDisplay());
    }

    public function testExportOverAnExistingFileRestrictsItsPermissions(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $exportFilePath = $this->dataDirectory . '/export.json';
        file_put_contents($exportFilePath, 'previous contents');
        chmod($exportFilePath, 0o644);

        $executionResult = self::runCommand('app:configuration:export', ['file-path' => $exportFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(0o600, fileperms($exportFilePath) & 0o777);
        $this->assertSame($this->getMapConfigurationExporter()->exportAsJson(), file_get_contents($exportFilePath));
    }

    public function testExportToADirectoryIsRefusedAndLeavesItsPermissionsUntouched(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $directoryPath = $this->dataDirectory . '/existing_directory';
        mkdir($directoryPath);
        chmod($directoryPath, 0o755);

        $executionResult = self::runCommand('app:configuration:export', ['file-path' => $directoryPath]);

        $this->assertCommandFailed($executionResult);
        clearstatcache();
        $this->assertSame(0o755, fileperms($directoryPath) & 0o777);
        $this->assertSame(
            sprintf('[ERROR] %s is a directory: give the path of the file to write.', $directoryPath),
            trim($this->flattenText($executionResult->getErrorOutput())),
        );
        $this->assertSame(['existing_directory', 'geoloc-map.sqlite'], $this->listDataDirectoryEntriesOtherThanSqliteJournals());
    }

    public function testExportPrintsAFilePathHoldingAConsoleTagAsGiven(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $exportFilePath = $this->dataDirectory . '/' . self::FILE_NAME_HOLDING_A_TAG;

        $executionResult = self::runCommand('app:configuration:export', ['file-path' => $exportFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(sprintf('Configuration exported to %s.', $exportFilePath), $this->flattenText($executionResult->getDisplay()));
    }

    public function testExportRefusalPrintsADirectoryPathHoldingAConsoleTagAsGiven(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $directoryPath = $this->dataDirectory . '/' . self::FILE_NAME_HOLDING_A_TAG;
        mkdir($directoryPath);

        $executionResult = self::runCommand('app:configuration:export', ['file-path' => $directoryPath]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(sprintf('%s is a directory', $directoryPath), $this->flattenText($executionResult->getErrorOutput()));
    }

    public function testExportIsRefusedWhenAnObjectCannotBeDecrypted(): void
    {
        $this->useDatabaseMode();
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->alterStoredQueryParameters('Van');
        $exportFilePath = $this->dataDirectory . '/export.json';

        $standardOutputExecutionResult = self::runCommand('app:configuration:export');
        $fileExecutionResult = self::runCommand('app:configuration:export', ['file-path' => $exportFilePath]);

        foreach ([$standardOutputExecutionResult, $fileExecutionResult] as $executionResult) {
            $this->assertCommandFailed($executionResult);
            $this->assertSame('', $executionResult->getOutput());
            $this->assertStringContainsString(' * carte « delivery_van », objet « Van »', $executionResult->getErrorOutput());
            $this->assertStringContainsString('Export refused: 1 object(s) cannot be decrypted, nothing was written.', $this->flattenText($executionResult->getErrorOutput()));
            $this->assertTextHoldsNoSecret($executionResult->getDisplay());
        }
        $this->assertFileDoesNotExist($exportFilePath);
    }

    public function testExportOfAnUnreadableBaseIsRefusedWithoutTheMessageOfTheDriver(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        file_put_contents($this->dataDirectory . '/geoloc-map.sqlite', 'not a SQLite base');
        self::bootKernel();

        $executionResult = self::runCommand('app:configuration:export');

        $this->assertCommandFailed($executionResult);
        $this->assertSame('', $executionResult->getOutput());
        $this->assertStringContainsString('[ERROR] Export refused: the base cannot be read (Doctrine\\DBAL\\', $this->flattenText($executionResult->getErrorOutput()));
        $this->assertStringNotContainsString('SQLSTATE', $executionResult->getErrorOutput());
    }

    public function testImportReplacesTheStoredMapsWithTheMapsOfTheFile(): void
    {
        $this->useDatabaseMode();
        $this->storeMapConfigurations([['mapName' => 'previous_map']]);
        $fixtureMapConfigurations = $this->readProjectJsonFile('tests/Fixtures/geoloc_test.json');
        $importFilePath = $this->writeImportFile($fixtureMapConfigurations);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(array_column($fixtureMapConfigurations, 'mapName'), $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertStringContainsString(' * Deleted (1): previous_map', $executionResult->getDisplay());
        $this->assertStringContainsString(
            sprintf('%d map(s) imported: the stored configuration is replaced.', count($fixtureMapConfigurations)),
            $this->flattenText($executionResult->getDisplay()),
        );
    }

    public function testDryRunShowsThePreviewAndWritesNothing(): void
    {
        $this->useDatabaseMode();
        $this->storeMapConfigurations([
            ['mapName' => 'map_a'],
            ['mapName' => 'map_b', 'default_zoom_level' => 10],
            ['mapName' => 'map_c', 'time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00']]],
        ]);
        $rowCountsBeforeImport = $this->countConfigurationRows();
        $importFilePath = $this->writeImportFile([
            ['mapName' => 'map_b', 'default_zoom_level' => 14],
            ['mapName' => 'map_c', 'time_ranges' => [['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00']]],
            $this->buildDeliveryVanMap(self::SECRET_API_KEY),
        ]);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath, '--dry-run' => true]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame($rowCountsBeforeImport, $this->countConfigurationRows());
        $this->assertSame(['map_a', 'map_b', 'map_c'], $this->fetchStoredMapNamesOrderedBy('id'));
        $display = $executionResult->getDisplay();
        $this->assertStringContainsString(' * Added (1): delivery_van', $display);
        $this->assertStringContainsString(' * Modified (1): map_b', $display);
        $this->assertStringContainsString(' * Deleted (1): map_a', $display);
        $this->assertStringContainsString(' * Unchanged (1): map_c', $display);
        $this->assertStringContainsString('Dry run: nothing was written.', $this->flattenText($display));
        $this->assertTextHoldsNoSecret($display);
    }

    public function testInvalidFileIsRefusedWithLocatedMessagesAndWritesNothing(): void
    {
        $this->useDatabaseMode();
        $this->storeMapConfigurations([['mapName' => 'map_a']]);
        $rowCountsBeforeImport = $this->countConfigurationRows();
        $importFilePath = $this->writeImportFile([
            ['mapName' => 'first_map'],
            ['mapName' => 'second_map', 'time_ranges' => [['days' => ['Monday', 'Tuesday', 'Mondy'], 'startTime' => '08:00', 'endTime' => '18:00']]],
        ]);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(" * Carte « second_map » (2e du fichier), time_ranges[0].days[2] : « Mondy » n'est pas un jour reconnu.", $executionResult->getErrorOutput());
        $this->assertStringContainsString('No map was imported.', $executionResult->getErrorOutput());
        $this->assertSame($rowCountsBeforeImport, $this->countConfigurationRows());
    }

    public function testWarningsAreListedWithTheirTextAsWritten(): void
    {
        $this->useDatabaseMode();
        $importFilePath = $this->writeImportFile([['mapName' => 'map_a', '<fg=red>colour' => 'blue']]);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath, '--dry-run' => true]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(' * Carte « map_a » (1re du fichier) : la clé « <fg=red>colour » est inconnue et sera ignorée.', $executionResult->getDisplay());
    }

    public function testMissingFileIsRefused(): void
    {
        $this->useDatabaseMode();
        $missingFilePath = $this->dataDirectory . '/missing.json';

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $missingFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(sprintf('Cannot read the file %s.', $missingFilePath), $this->flattenText($executionResult->getErrorOutput()));
    }

    public function testMissingFileIsRefusedWithItsPathHoldingAConsoleTagPrintedAsGiven(): void
    {
        $this->useDatabaseMode();
        $missingFilePath = $this->dataDirectory . '/' . self::FILE_NAME_HOLDING_A_TAG;

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $missingFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(sprintf('Cannot read the file %s.', $missingFilePath), $this->flattenText($executionResult->getErrorOutput()));
    }

    public function testDryRunNotePrintsAnObjectNameHoldingAConsoleTagAsStored(): void
    {
        $this->useDatabaseMode();
        $deliveryVanMap = $this->buildDeliveryVanMap(self::SECRET_API_KEY);
        $deliveryVanMap['objects'][0]['name'] = self::OBJECT_NAME_HOLDING_A_TAG;
        $this->storeMapConfigurations([$deliveryVanMap]);
        $this->alterStoredQueryParameters(self::OBJECT_NAME_HOLDING_A_TAG);
        $importFilePath = $this->writeImportFile([$deliveryVanMap]);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath, '--dry-run' => true]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(sprintf("l'objet «\u{202F}%s\u{202F}»", self::OBJECT_NAME_HOLDING_A_TAG), $this->flattenText($executionResult->getDisplay()));
    }

    public function testFileLargerThanTheUploadLimitIsImported(): void
    {
        $this->useDatabaseMode();
        $importFilePath = $this->dataDirectory . '/large.json';
        file_put_contents($importFilePath, str_pad('[{"mapName": "map_of_a_large_file"}]', ConfigurationImportType::MAXIMUM_FILE_SIZE_IN_BYTES + 1));

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(['map_of_a_large_file'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testImportStoresTheQueryParametersWithoutPrintingThem(): void
    {
        $this->useDatabaseMode();
        $importFilePath = $this->writeImportFile([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertTextHoldsNoSecret($executionResult->getDisplay());
        $this->assertStringContainsString(self::SECRET_API_KEY, $this->getMapConfigurationExporter()->exportAsJson());
    }

    public function testImportWritesOneImportBackupOfTheImportedConfiguration(): void
    {
        $this->useDatabaseMode();
        $this->storeMapConfigurations([['mapName' => 'previous_map']]);
        $importFilePath = $this->writeImportFile([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $backups = $this->getConfigurationBackupStore()->list();
        $this->assertCount(1, $backups);
        $this->assertSame(ConfigurationBackupReason::Import, $backups[0]->reason);
        $this->assertStringContainsString('-import-1maps', $backups[0]->id);
        $this->assertSame(
            $this->getMapConfigurationExporter()->exportAsJson(),
            $this->getConfigurationBackupStore()->readDecryptedContents($backups[0]->id),
        );
        $this->assertStringNotContainsString('[WARNING]', $executionResult->getDisplay());
    }

    public function testDryRunWritesNoBackup(): void
    {
        $this->useDatabaseMode();
        $importFilePath = $this->writeImportFile([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath, '--dry-run' => true]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame([], $this->getConfigurationBackupStore()->list());
        $this->assertDirectoryDoesNotExist($this->dataDirectory . '/backups');
    }

    public function testImportIsKeptWithAWarningWhenTheBackupCannotBeWritten(): void
    {
        $this->useDatabaseMode();
        touch($this->dataDirectory . '/backups');
        $importFilePath = $this->writeImportFile([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $display = $this->flattenText($executionResult->getDisplay());
        $this->assertStringContainsString('1 map(s) imported: the stored configuration is replaced.', $display);
        $this->assertStringContainsString('[WARNING] The configuration is imported, but the backup failed: the error is logged.', $display);
    }

    public function testDatabaseFailureDuringTheReplacementIsRefusedAndLoggedWithoutTheDriverMessage(): void
    {
        $this->useDatabaseMode();
        $this->storeMapConfigurations([['mapName' => 'kept_map']]);
        $logger = new BufferingLogger();
        static::getContainer()->set('monolog.logger.configuration_backup', $logger);
        $importFilePath = $this->writeImportFile([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->makeEveryFlushFailWithALostConnection(sprintf(
            'An exception occurred while executing a query: INSERT INTO map_definition (name) VALUES (?) with params ["%s"]',
            self::SECRET_API_KEY,
        ));

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString('[ERROR] The import failed, the error is logged: no map was replaced.', $this->flattenText($executionResult->getErrorOutput()));
        $this->assertTextHoldsNoSecret($executionResult->getDisplay());
        $this->assertSame(['kept_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->getConfigurationBackupStore()->list());
        $this->assertSame(
            [[LogLevel::ERROR, 'Configuration import failed, nothing was replaced: Doctrine\DBAL\Exception\ConnectionException < Doctrine\DBAL\Driver\PDO\Exception < PDOException', []]],
            $logger->cleanLogs(),
        );
    }

    public function testBaseThatCannotBeReadIsRefusedAndLoggedWithoutTheDriverMessage(): void
    {
        $this->useDatabaseMode();
        $logger = new BufferingLogger();
        static::getContainer()->set('monolog.logger.configuration_backup', $logger);
        $importFilePath = $this->writeImportFile([$this->buildDeliveryVanMap(self::SECRET_API_KEY)]);
        $this->getDatabaseConnection()->executeStatement('DROP TABLE map_definition');

        $executionResult = self::runCommand('app:configuration:import', ['file-path' => $importFilePath]);

        $this->assertCommandFailed($executionResult);
        $display = $this->flattenText($executionResult->getErrorOutput());
        $this->assertStringContainsString('[ERROR] The import failed, the error is logged: no map was replaced.', $display);
        $this->assertStringNotContainsString('no such table', $display);
        $this->assertSame(
            [[LogLevel::ERROR, 'Configuration import failed, nothing was replaced: Doctrine\DBAL\Exception\TableNotFoundException < Doctrine\DBAL\Driver\PDO\Exception < PDOException', []]],
            $logger->cleanLogs(),
        );
    }

    public function testJsonModeRefusesBothCommandsWithoutCreatingTheDataDirectory(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($this->dataDirectory);
        self::bootKernel();

        $exportExecutionResult = self::runCommand('app:configuration:export');
        $importExecutionResult = self::runCommand('app:configuration:import', ['file-path' => dirname(__DIR__) . '/Fixtures/geoloc_test.json']);

        $this->assertCommandFailed($exportExecutionResult);
        $this->assertSame('', $exportExecutionResult->getOutput());
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to export.', $this->flattenText($exportExecutionResult->getErrorOutput()));
        $this->assertCommandFailed($importExecutionResult);
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.', $this->flattenText($importExecutionResult->getErrorOutput()));
        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    private function useDatabaseMode(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
    }

    /**
     * @param list<array<string, mixed>> $mapConfigurations
     */
    private function writeImportFile(array $mapConfigurations): string
    {
        $importFilePath = $this->dataDirectory . '/import.json';
        file_put_contents($importFilePath, json_encode($mapConfigurations, JSON_THROW_ON_ERROR));

        return $importFilePath;
    }

    private function getMapConfigurationExporter(): MapConfigurationExporter
    {
        $mapConfigurationExporter = static::getContainer()->get(MapConfigurationExporter::class);
        $this->assertInstanceOf(MapConfigurationExporter::class, $mapConfigurationExporter);

        return $mapConfigurationExporter;
    }

    private function getConfigurationBackupStore(): ConfigurationBackupStore
    {
        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);

        return $configurationBackupStore;
    }

    /**
     * @return list<string>
     */
    private function listDataDirectoryEntriesOtherThanSqliteJournals(): array
    {
        $entryNames = scandir($this->dataDirectory);
        $this->assertIsArray($entryNames);

        return array_values(array_diff($entryNames, ['.', '..', 'geoloc-map.sqlite-shm', 'geoloc-map.sqlite-wal']));
    }

    /**
     * The blocks of the console style wrap long lines, which would split a sentence.
     */
    private function flattenText(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }

    private function assertTextHoldsNoSecret(string $text): void
    {
        $this->assertStringNotContainsString(self::SECRET_API_KEY, (string) preg_replace('/\s+/', '', $text));
    }
}
