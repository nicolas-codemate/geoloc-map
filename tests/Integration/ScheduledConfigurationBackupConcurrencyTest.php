<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Scheduler\Message\RunScheduledConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationExporter;
use App\Service\MapConfigurationImporter;
use App\Service\ScheduledConfigurationBackupRunStore;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\Process;

/**
 * Runs scheduled backups in this process while another process imports configurations, both on the same SQLite file and backups directory.
 * Two processes in one container do not cover two containers on a named volume: the deployment check covers that part.
 */
#[Group('slow')]
class ScheduledConfigurationBackupConcurrencyTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const int IMPORT_COUNT = 10;

    private const int MAP_COUNT_PER_CONFIGURATION = 12;

    // High enough that the rotation deletes no snapshot written during the test.
    private const string BACKUP_RETENTION_COUNT = '1000';

    private string $dataDirectory;

    private MessageBusInterface $messageBus;

    private ServicesResetterInterface $servicesResetter;

    private ScheduledConfigurationBackupRunStore $runStore;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceBackupRetentionCountEnvironmentValue(self::BACKUP_RETENTION_COUNT);
        $this->createDatabaseSchema(self::bootKernel());

        $messageBus = static::getContainer()->get(MessageBusInterface::class);
        $this->assertInstanceOf(MessageBusInterface::class, $messageBus);
        $this->messageBus = $messageBus;
        $servicesResetter = static::getContainer()->get(ServicesResetterInterface::class);
        $this->assertInstanceOf(ServicesResetterInterface::class, $servicesResetter);
        $this->servicesResetter = $servicesResetter;
        $runStore = static::getContainer()->get(ScheduledConfigurationBackupRunStore::class);
        $this->assertInstanceOf(ScheduledConfigurationBackupRunStore::class, $runStore);
        $this->runStore = $runStore;
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testScheduledBackupsDuringImportsOfAnotherProcessOnlyHoldWholeConfigurations(): void
    {
        $importFilePaths = [
            $this->writeImportFile('depot_configuration.json', $this->buildConfiguration('depot', 'Dépôt fermé')),
            $this->writeImportFile('agency_configuration.json', $this->buildConfiguration('agency', 'Agence fermée')),
        ];
        $expectedExports = [
            $this->importInThisProcessAndExport($importFilePaths[0]),
            $this->importInThisProcessAndExport($importFilePaths[1]),
        ];

        // The number of runs depends on the machine speed: the statuses are checked together, so the assertion count stays the same.
        $scheduledRunStatuses = [];
        for ($importIndex = 0; $importIndex < self::IMPORT_COUNT; ++$importIndex) {
            $importProcess = $this->startImportProcess($importFilePaths[$importIndex % 2]);

            $runCountStartedWhileImportRunning = 0;
            while ($importProcess->isRunning()) {
                $scheduledRunStatuses[] = $this->runScheduledBackup();
                ++$runCountStartedWhileImportRunning;
            }

            $importProcessOutput = $importProcess->getOutput() . $importProcess->getErrorOutput();
            $this->assertTrue($importProcess->isSuccessful(), $importProcessOutput);
            $this->assertStringNotContainsString('database is locked', $importProcessOutput);
            $this->assertGreaterThan(0, $runCountStartedWhileImportRunning, 'No scheduled run started while the import process was running.');
        }
        $scheduledRunStatuses[] = $this->runScheduledBackup();

        $expectedRunStatuses = [ConfigurationBackupRecordingStatus::Created, ConfigurationBackupRecordingStatus::IdenticalToNewest];
        $unexpectedRunStatuses = array_values(array_filter(
            $scheduledRunStatuses,
            static fn (?ConfigurationBackupRecordingStatus $scheduledRunStatus): bool => !in_array($scheduledRunStatus, $expectedRunStatuses, true),
        ));
        $this->assertSame([], $unexpectedRunStatuses, 'These scheduled runs neither created a backup nor found the configuration identical to the newest one.');
        $this->assertSame('ok', $this->fetchPragma('integrity_check'));

        $backupStore = $this->getBackupStore();
        $backups = $backupStore->list();
        $this->assertNotEmpty($backups);
        $backupIdsHoldingNeitherConfiguration = [];
        foreach ($backups as $backup) {
            if (!in_array($backupStore->readDecryptedContents($backup->id), $expectedExports, true)) {
                $backupIdsHoldingNeitherConfiguration[] = $backup->id;
            }
        }
        $this->assertSame([], $backupIdsHoldingNeitherConfiguration, 'These backups hold neither of the two imported configurations.');

        $lastImportedExport = $expectedExports[(self::IMPORT_COUNT - 1) % 2];
        $this->assertSame($lastImportedExport, $this->exportCurrentConfiguration());
        $this->assertSame($lastImportedExport, $backupStore->readDecryptedContents($backups[0]->id));
    }

    private function runScheduledBackup(): ?ConfigurationBackupRecordingStatus
    {
        $this->messageBus->dispatch(new RunScheduledConfigurationBackup());
        // The worker resets the services after each message; without it the test kernel keeps every query and log line in memory.
        $this->servicesResetter->reset();

        return $this->runStore->findLast()?->status;
    }

    private function startImportProcess(string $importFilePath): Process
    {
        $encryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'];
        $this->assertIsString($encryptionKey);

        // The trait sets $_ENV and $_SERVER only: the child process gets its environment here.
        $importProcess = new Process(
            ['php', 'bin/console', 'app:configuration:import', $importFilePath, '--no-interaction'],
            dirname(__DIR__, 2),
            [
                'APP_ENV' => 'test',
                'GEOLOC_CONFIG_STORAGE' => 'database',
                'GEOLOC_DATA_DIR' => $this->dataDirectory,
                'GEOLOC_ENCRYPTION_KEY' => $encryptionKey,
                'GEOLOC_BACKUP_RETENTION_COUNT' => self::BACKUP_RETENTION_COUNT,
                'SHELL_VERBOSITY' => '0',
            ],
        );
        $importProcess->start();

        return $importProcess;
    }

    private function importInThisProcessAndExport(string $importFilePath): string
    {
        $importer = static::getContainer()->get(MapConfigurationImporter::class);
        $this->assertInstanceOf(MapConfigurationImporter::class, $importer);

        $importAnalysisResult = $importer->analyseFileContents((string) file_get_contents($importFilePath));
        $this->assertFalse($importAnalysisResult->hasErrors(), implode("\n", $importAnalysisResult->errors));
        $importer->replaceConfiguration($importAnalysisResult, $importer->buildPreview($importAnalysisResult)->configurationFingerprint);

        return $this->exportCurrentConfiguration();
    }

    private function exportCurrentConfiguration(): string
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();

        $exporter = static::getContainer()->get(MapConfigurationExporter::class);
        $this->assertInstanceOf(MapConfigurationExporter::class, $exporter);

        return $exporter->exportAsJson();
    }

    /**
     * Several maps with encrypted objects make each export read the base many times, so an import can commit between two of its reads.
     *
     * @return list<array<string, mixed>>
     */
    private function buildConfiguration(string $mapNamePrefix, string $customMessage): array
    {
        $mapConfigurations = [];
        for ($mapNumber = 1; $mapNumber <= self::MAP_COUNT_PER_CONFIGURATION; ++$mapNumber) {
            $mapConfigurations[] = [
                'mapName' => sprintf('%s_%02d', $mapNamePrefix, $mapNumber),
                'custom_message' => $customMessage,
                'time_ranges' => [
                    ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'],
                    ['days' => ['Saturday', 'Sunday'], 'startTime' => 'closed'],
                ],
                'objects' => [
                    $this->buildGeolocatedObject('Van', $mapNamePrefix, $mapNumber),
                    $this->buildGeolocatedObject('Truck', $mapNamePrefix, $mapNumber),
                ],
            ];
        }

        return $mapConfigurations;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildGeolocatedObject(string $objectName, string $mapNamePrefix, int $mapNumber): array
    {
        return [
            'name' => $objectName,
            'url' => 'https://api.example.com/' . strtolower($objectName),
            'query_params' => ['api_key' => sprintf('secret-%s-%s-%02d', strtolower($objectName), $mapNamePrefix, $mapNumber)],
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ];
    }

    /**
     * @param list<array<string, mixed>> $mapConfigurations
     */
    private function writeImportFile(string $fileName, array $mapConfigurations): string
    {
        $importFilePath = $this->dataDirectory . '/' . $fileName;
        (new Filesystem())->dumpFile($importFilePath, json_encode($mapConfigurations, JSON_THROW_ON_ERROR));

        return $importFilePath;
    }

    private function getBackupStore(): ConfigurationBackupStore
    {
        $backupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $backupStore);

        return $backupStore;
    }
}
