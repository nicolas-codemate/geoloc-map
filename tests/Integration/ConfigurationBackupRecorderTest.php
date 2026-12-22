<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Model\ConfigurationBackupRecordingResult;
use App\Repository\MapDefinitionRepository;
use App\Service\BackupDestinationSynchronizationRequest;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\FileEncrypter;
use App\Service\GeolocatedObjectDefinitionLoader;
use App\Service\GeolocDataDirectory;
use App\Service\MapConfigurationExporter;
use App\Service\MapConfigurationImporter;
use App\Service\MapDefinitionConverter;
use App\Service\OwnerOnlyFileWriter;
use App\Service\StoredMapPivotReader;
use App\Tests\Support\BufferedLogMessagesTrait;
use App\Tests\Support\ConfigurationBackupIdsTrait;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

class ConfigurationBackupRecorderTest extends KernelTestCase
{
    use BufferedLogMessagesTrait;
    use ConfigurationBackupIdsTrait;
    use DeliveryVanMapTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-recorder-7d2e91';

    private const string DEFAULT_RETENTION_COUNT = '30';

    private string $backupsDirectory;

    private BufferingLogger $logger;

    private MockClock $clock;

    private BackupDestinationSynchronizationRequest $backupDestinationSynchronizationRequest;

    protected function setUp(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->backupsDirectory = $dataDirectory . '/backups';
        $this->logger = new BufferingLogger();
        $this->clock = new MockClock('2026-12-07 09:00:00', 'UTC');
        $this->backupDestinationSynchronizationRequest = new BackupDestinationSynchronizationRequest();
        $this->createDatabaseSchema(self::bootKernel());
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testFirstRecordWritesTheExportedConfiguration(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recordingResult->status);
        $this->assertTrue($this->backupDestinationSynchronizationRequest->takeRequest());
        $this->assertNotNull($recordingResult->backup);
        $this->assertSame(ConfigurationBackupReason::Modification, $recordingResult->backup->reason);
        $this->assertSame(1, $recordingResult->backup->mapCount);
        $this->assertSame([$recordingResult->backup->id], $this->listBackupIds($this->createStore()));
        $this->assertSame($this->createExporter()->exportAsJson(), $this->createStore()->readDecryptedContents($recordingResult->backup->id));
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $this->readBackupFile($recordingResult->backup->id));
        $this->assertContains(
            sprintf('Configuration backup "%s" created, deleted by rotation: none', $recordingResult->backup->id),
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testSameConfigurationRecordedAgainWritesNothing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $recorder = $this->createRecorder();
        $firstRecordingResult = $recorder->record(ConfigurationBackupReason::Modification);
        $this->backupDestinationSynchronizationRequest->takeRequest();

        $secondRecordingResult = $recorder->record(ConfigurationBackupReason::Modification);
        $manualRecordingResult = $recorder->record(ConfigurationBackupReason::Manual);

        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $secondRecordingResult->status);
        $this->assertTrue($this->backupDestinationSynchronizationRequest->takeRequest());
        $this->assertEquals($firstRecordingResult->backup, $secondRecordingResult->backup);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $manualRecordingResult->status);
        $this->assertEquals($firstRecordingResult->backup, $manualRecordingResult->backup);
        $this->assertCount(1, $this->listBackupIds($this->createStore()));
    }

    public function testBeforeRestoreIdenticalToTheNewestWritesNothing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $recorder = $this->createRecorder();
        $firstRecordingResult = $recorder->record(ConfigurationBackupReason::Modification);

        $beforeRestoreRecordingResult = $recorder->record(ConfigurationBackupReason::BeforeRestore);

        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $beforeRestoreRecordingResult->status);
        $this->assertNotNull($firstRecordingResult->backup);
        $this->assertEquals($firstRecordingResult->backup, $beforeRestoreRecordingResult->backup);
        $this->assertSame([$firstRecordingResult->backup->id], $this->listBackupIds($this->createStore()));
    }

    public function testBeforeRestoreBeyondTheRetentionDeletesNothing(): void
    {
        $recorder = $this->createRecorder('2');
        $writtenBackupIds = [];
        foreach (['first_van', 'second_van'] as $mapName) {
            $this->storeDeliveryVanMap(self::SECRET_API_KEY, $mapName);
            $writtenBackupIds[] = $recorder->record(ConfigurationBackupReason::Modification)->backup?->id;
        }
        $this->storeDeliveryVanMap(self::SECRET_API_KEY, 'third_van');

        $beforeRestoreRecordingResult = $recorder->record(ConfigurationBackupReason::BeforeRestore);

        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $beforeRestoreRecordingResult->status);
        $this->assertNotNull($beforeRestoreRecordingResult->backup);
        $this->assertSame([$beforeRestoreRecordingResult->backup->id, ...array_reverse($writtenBackupIds)], $this->listBackupIds($this->createStore()));
        $this->assertContains(
            sprintf('Configuration backup "%s" created, deleted by rotation: none', $beforeRestoreRecordingResult->backup->id),
            $this->cleanLogMessages(LogLevel::INFO),
        );

        $restoreRecordingResult = $recorder->record(ConfigurationBackupReason::Restore);

        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreRecordingResult->status);
        $this->assertSame([$beforeRestoreRecordingResult->backup->id, $writtenBackupIds[1]], $this->listBackupIds($this->createStore()));
    }

    public function testStoredChangeWritesANewBackup(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $recorder = $this->createRecorder();
        $recorder->record(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet', 'custom_message' => 'Vélos au dépôt']]);

        $recordingResult = $recorder->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recordingResult->status);
        $this->assertNotNull($recordingResult->backup);
        $this->assertSame(2, $recordingResult->backup->mapCount);
        $this->assertCount(2, $this->listBackupIds($this->createStore()));
        $this->assertStringContainsString('Vélos au dépôt', $this->createStore()->readDecryptedContents($recordingResult->backup->id));
    }

    public function testNewestBackupWithUnroundedDefaultCoordinatesCountsAsIdenticalToTheRoundedBase(): void
    {
        $this->storeMapConfigurations([['mapName' => 'fleet', 'default_latitude' => 48.123456789, 'default_longitude' => 2.987654321]]);
        $roundedConfigurationJson = $this->createExporter()->exportAsJson();
        $this->assertStringContainsString('48.1234568', $roundedConfigurationJson);
        $unroundedConfigurationJson = str_replace(['48.1234568', '2.9876543'], ['48.123456789', '2.987654321'], $roundedConfigurationJson);
        (new Filesystem())->mkdir($this->backupsDirectory);
        $unroundedBackup = $this->createStore()->write($unroundedConfigurationJson, ConfigurationBackupReason::Modification, 1);

        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $recordingResult->status);
        $this->assertEquals($unroundedBackup, $recordingResult->backup);
        $this->assertSame([$unroundedBackup->id], $this->listBackupIds($this->createStore()));
    }

    public function testNewestBackupWithDefaultCoordinatesThatRoundDifferentlyWritesANewBackup(): void
    {
        $this->storeMapConfigurations([['mapName' => 'fleet', 'default_latitude' => 48.1234568, 'default_longitude' => 2.9876543]]);
        $storedConfigurationJson = $this->createExporter()->exportAsJson();
        $movedConfigurationJson = str_replace('48.1234568', '48.12345', $storedConfigurationJson);
        (new Filesystem())->mkdir($this->backupsDirectory);
        $this->createStore()->write($movedConfigurationJson, ConfigurationBackupReason::Modification, 1);

        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recordingResult->status);
        $this->assertCount(2, $this->listBackupIds($this->createStore()));
    }

    public function testNewestBackupWithABoundTheImportFillsInCountsAsIdenticalToTheBase(): void
    {
        $this->storeMapConfigurations([['mapName' => 'fleet', 'time_ranges' => [['days' => ['Saturday'], 'startTime' => '09:00', 'endTime' => '23:59']]]]);
        $storedConfigurationJson = $this->createExporter()->exportAsJson();
        $this->assertStringContainsString('"endTime": "23:59"', $storedConfigurationJson);
        $configurationJsonWithoutEndTime = preg_replace('/,\s*"endTime": "23:59"/', '', $storedConfigurationJson);
        $this->assertIsString($configurationJsonWithoutEndTime);
        $this->assertNotSame($storedConfigurationJson, $configurationJsonWithoutEndTime);
        (new Filesystem())->mkdir($this->backupsDirectory);
        $backupWithoutEndTime = $this->createStore()->write($configurationJsonWithoutEndTime, ConfigurationBackupReason::Modification, 1);

        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $recordingResult->status);
        $this->assertEquals($backupWithoutEndTime, $recordingResult->backup);
        $this->assertSame([$backupWithoutEndTime->id], $this->listBackupIds($this->createStore()));
    }

    public function testNewestBackupHoldingAKeptValueAndABoundTheImportFillsInCountsAsIdenticalToTheBase(): void
    {
        $this->storeMapConfigurations([[
            'mapName' => 'my car',
            'refresh_interval' => 1500,
            'time_ranges' => [['days' => ['Saturday'], 'startTime' => '09:00', 'endTime' => '23:59']],
        ]]);
        $storedConfigurationJson = $this->createExporter()->exportAsJson();
        $this->assertStringContainsString('"refresh_interval": 1500', $storedConfigurationJson);
        $configurationJsonWithoutEndTime = preg_replace('/,\s*"endTime": "23:59"/', '', $storedConfigurationJson);
        $this->assertIsString($configurationJsonWithoutEndTime);
        $this->assertNotSame($storedConfigurationJson, $configurationJsonWithoutEndTime);
        (new Filesystem())->mkdir($this->backupsDirectory);
        $backupWithoutEndTime = $this->createStore()->write($configurationJsonWithoutEndTime, ConfigurationBackupReason::Modification, 1);

        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $recordingResult->status);
        $this->assertEquals($backupWithoutEndTime, $recordingResult->backup);
        $this->assertSame([$backupWithoutEndTime->id], $this->listBackupIds($this->createStore()));
    }

    /**
     * @return iterable<string, array{callable(string): string}>
     */
    public static function newestBackupThatIsNotAListOfMapsProvider(): iterable
    {
        yield 'contents that are not JSON' => [static fn (string $unroundedConfigurationJson): string => 'not a JSON document'];
        yield 'JSON scalar' => [static fn (string $unroundedConfigurationJson): string => '42'];
        yield 'list holding an entry that is not a map' => [
            static fn (string $unroundedConfigurationJson): string => substr(rtrim($unroundedConfigurationJson), 0, -1) . ', "not a map"]',
        ];
    }

    /**
     * @param callable(string): string $alterUnroundedConfigurationJson
     */
    #[DataProvider('newestBackupThatIsNotAListOfMapsProvider')]
    public function testNewestBackupThatIsNotAListOfMapsCountsAsDifferentWithoutFailing(callable $alterUnroundedConfigurationJson): void
    {
        $this->storeMapConfigurations([['mapName' => 'fleet', 'default_latitude' => 48.123456789, 'default_longitude' => 2.987654321]]);
        $roundedConfigurationJson = $this->createExporter()->exportAsJson();
        $unroundedConfigurationJson = str_replace(['48.1234568', '2.9876543'], ['48.123456789', '2.987654321'], $roundedConfigurationJson);
        (new Filesystem())->mkdir($this->backupsDirectory);
        $this->createStore()->write($alterUnroundedConfigurationJson($unroundedConfigurationJson), ConfigurationBackupReason::Modification, 1);

        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recordingResult->status);
        $this->assertCount(2, $this->listBackupIds($this->createStore()));
    }

    public function testNewestBackupThatCannotBeDecryptedCountsAsDifferent(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $recorder = $this->createRecorder();
        $firstRecordingResult = $recorder->record(ConfigurationBackupReason::Modification);
        $this->assertNotNull($firstRecordingResult->backup);
        $firstBackupFilePath = $this->backupFilePath($firstRecordingResult->backup->id);
        $encryptedContents = $this->readBackupFile($firstRecordingResult->backup->id);
        $encryptedContents[-1] = chr(ord($encryptedContents[-1]) ^ 0x01);
        file_put_contents($firstBackupFilePath, $encryptedContents);

        $recordingResult = $recorder->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recordingResult->status);
        $this->assertCount(2, $this->listBackupIds($this->createStore()));
        $this->assertContains(
            sprintf('Configuration backup "%s" cannot be decrypted: it is altered, truncated, or encrypted with another key than GEOLOC_ENCRYPTION_KEY. A new backup is written.', $firstRecordingResult->backup->id),
            $this->cleanLogMessages(LogLevel::WARNING),
        );
    }

    public function testRotationKeepsTheNewestBackupsAndLeavesForeignFiles(): void
    {
        $foreignFilePath = $this->backupsDirectory . '/notes.txt';
        (new Filesystem())->dumpFile($foreignFilePath, 'foreign');
        $recorder = $this->createRecorder('3');

        $recordingResults = [];
        for ($recordingNumber = 1; $recordingNumber <= 4; ++$recordingNumber) {
            $this->storeDeliveryVanMap(self::SECRET_API_KEY, sprintf('delivery_van_%d', $recordingNumber));
            $recordingResults[] = $recorder->record(ConfigurationBackupReason::Modification);
        }

        $writtenBackupIds = array_map(
            static fn (ConfigurationBackupRecordingResult $recordingResult): string => $recordingResult->backup?->id ?? '',
            $recordingResults,
        );
        $this->assertSame(array_reverse(array_slice($writtenBackupIds, 1)), $this->listBackupIds($this->createStore()));
        $this->assertFileDoesNotExist($this->backupFilePath($writtenBackupIds[0]));
        $this->assertFileExists($foreignFilePath);
        $this->assertContains(
            sprintf('Configuration backup "%s" created, deleted by rotation: %s', $writtenBackupIds[3], $writtenBackupIds[0]),
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testIdenticalRecordingStillDeletesBackupsBeyondTheRetention(): void
    {
        $recorder = $this->createRecorder();
        $recordingResults = [];
        for ($recordingNumber = 1; $recordingNumber <= 4; ++$recordingNumber) {
            $this->storeDeliveryVanMap(self::SECRET_API_KEY, sprintf('delivery_van_%d', $recordingNumber));
            $recordingResults[] = $recorder->record(ConfigurationBackupReason::Modification);
        }
        $writtenBackupIds = array_map(
            static fn (ConfigurationBackupRecordingResult $recordingResult): string => $recordingResult->backup->id ?? '',
            $recordingResults,
        );

        $scheduledRecordingResult = $this->createRecorder('2')->record(ConfigurationBackupReason::Scheduled);

        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $scheduledRecordingResult->status);
        $this->assertSame($writtenBackupIds[3], $scheduledRecordingResult->backup?->id);
        $this->assertSame([$writtenBackupIds[3], $writtenBackupIds[2]], $this->listBackupIds($this->createStore()));
        $this->assertContains(
            sprintf(
                'Configuration backup "scheduled" not written: the configuration is identical to the newest backup "%s", deleted by rotation: %s, %s',
                $writtenBackupIds[3],
                $writtenBackupIds[1],
                $writtenBackupIds[0],
            ),
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testIdenticalRecordingWithinTheRetentionDeletesNothing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $recorder = $this->createRecorder();
        $firstRecordingResult = $recorder->record(ConfigurationBackupReason::Modification);
        $this->assertNotNull($firstRecordingResult->backup);

        $scheduledRecordingResult = $recorder->record(ConfigurationBackupReason::Scheduled);

        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $scheduledRecordingResult->status);
        $this->assertSame([$firstRecordingResult->backup->id], $this->listBackupIds($this->createStore()));
        $this->assertContains(
            sprintf('Configuration backup "scheduled" not written: the configuration is identical to the newest backup "%s", deleted by rotation: none', $firstRecordingResult->backup->id),
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testRetentionCountBelowTwoWritesNothing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $recordingResult = $this->createRecorder('1')->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Failed, $recordingResult->status);
        $this->assertSame([], $this->listBackupIds($this->createStore()));
        $errorMessages = $this->cleanLogMessages(LogLevel::ERROR);
        $this->assertSame(
            ['Configuration backup "modification" failed, the configuration itself is saved: App\Exception\InvalidBackupRetentionCountException'],
            $errorMessages,
        );
    }

    public function testFailedManualBackupDoesNotSayAConfigurationWasSaved(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $this->createRecorder('1')->record(ConfigurationBackupReason::Manual);

        $this->assertSame(
            ['Configuration backup "manual" failed, the configuration is not affected: App\Exception\InvalidBackupRetentionCountException'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testFailingExportGivesAFailedRecordingWithoutThrowing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $failingRepository = new class (self::getManagerRegistry()) extends MapDefinitionRepository {
            public function findAllWithTimeRules(): array
            {
                throw new RuntimeException('Simulated export failure');
            }
        };

        $recordingResult = $this->createRecorder(mapDefinitionRepository: $failingRepository)->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Failed, $recordingResult->status);
        $this->assertNull($recordingResult->backup);
        $this->assertSame([], $this->listBackupIds($this->createStore()));
        $this->assertSame(
            ['Configuration backup "modification" failed, the configuration itself is saved: RuntimeException'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testExportRunsWhileTheLockIsHeld(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $lockProbingRepository = new class (self::getManagerRegistry(), $this->backupsDirectory) extends MapDefinitionRepository {
            public ?bool $lockWasFreeDuringExport = null;

            public function __construct(ManagerRegistry $registry, private readonly string $backupsDirectory)
            {
                parent::__construct($registry);
            }

            public function findAllWithTimeRules(): array
            {
                $competingLock = (new LockFactory(new FlockStore($this->backupsDirectory)))->createLock('configuration-backup');
                $this->lockWasFreeDuringExport = $competingLock->acquire(false);
                if ($this->lockWasFreeDuringExport) {
                    $competingLock->release();
                }

                return parent::findAllWithTimeRules();
            }
        };

        $recordingResult = $this->createRecorder(mapDefinitionRepository: $lockProbingRepository)->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recordingResult->status);
        $this->assertFalse($lockProbingRepository->lockWasFreeDuringExport, 'The export ran without the backup lock.');
    }

    public function testLockFileSitsInTheBackupsDirectory(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $lockFilePaths = glob($this->backupsDirectory . '/sf.configuration-backup.*.lock');
        $this->assertIsArray($lockFilePaths);
        $this->assertCount(1, $lockFilePaths, 'The lock file is not in the backups directory.');
        $this->assertSame([], glob(sys_get_temp_dir() . '/sf.configuration-backup.*.lock'));
    }

    public function testConfigurationWithoutAnyMapWritesNothing(): void
    {
        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::EmptyConfiguration, $recordingResult->status);
        $this->assertNull($recordingResult->backup);
        $this->assertSame([], $this->listBackupIds($this->createStore()));
        $this->assertFalse($this->backupDestinationSynchronizationRequest->takeRequest());
    }

    public function testConfigurationWithAnObjectThatCannotBeDecryptedWritesNothing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->alterStoredQueryParameters('Van');

        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::UnreadableConfiguration, $recordingResult->status);
        $this->assertSame(['carte « delivery_van », objet « Van »'], $recordingResult->unreadableObjectLabels);
        $this->assertSame([], $this->listBackupIds($this->createStore()));
        $this->assertFalse($this->backupDestinationSynchronizationRequest->takeRequest());
        $this->assertSame(
            ['Configuration backup "modification" not written: 1 objects cannot be decrypted (carte « delivery_van », objet « Van »)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testBackupsPathThatIsARegularFileGivesAFailedRecordingWithoutThrowing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        (new Filesystem())->dumpFile($this->backupsDirectory, 'not a directory');

        $recordingResult = $this->createRecorder()->record(ConfigurationBackupReason::Modification);

        $this->assertSame(ConfigurationBackupRecordingStatus::Failed, $recordingResult->status);
        $this->assertFalse($this->backupDestinationSynchronizationRequest->takeRequest());
        $this->assertSame(
            ['Configuration backup "modification" failed, the configuration itself is saved: Symfony\Component\Filesystem\Exception\IOException'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    private function createRecorder(
        string $configuredRetentionCount = self::DEFAULT_RETENTION_COUNT,
        ?MapDefinitionRepository $mapDefinitionRepository = null,
    ): ConfigurationBackupRecorder {
        return new ConfigurationBackupRecorder(
            $this->createExporter($mapDefinitionRepository),
            $this->createStore(),
            static::getContainer()->get(MapConfigurationImporter::class),
            new ConfigurationBackupRetentionCount($configuredRetentionCount),
            $this->backupDestinationSynchronizationRequest,
            $this->logger,
        );
    }

    private function createExporter(?MapDefinitionRepository $mapDefinitionRepository = null): MapConfigurationExporter
    {
        $container = static::getContainer();

        return new MapConfigurationExporter(
            new StoredMapPivotReader(
                $mapDefinitionRepository ?? $container->get(MapDefinitionRepository::class),
                $container->get(GeolocatedObjectDefinitionLoader::class),
                $container->get(MapDefinitionConverter::class),
            ),
            $this->clock,
            $this->getDatabaseConnection(),
        );
    }

    private function createStore(): ConfigurationBackupStore
    {
        $container = static::getContainer();
        $fileEncrypter = $container->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);
        $geolocDataDirectory = $container->get(GeolocDataDirectory::class);
        $this->assertInstanceOf(GeolocDataDirectory::class, $geolocDataDirectory);

        return new ConfigurationBackupStore(
            $fileEncrypter,
            new Filesystem(),
            new OwnerOnlyFileWriter(new Filesystem()),
            $this->clock,
            static fn (): GeolocDataDirectory => $geolocDataDirectory,
        );
    }

    private static function getManagerRegistry(): ManagerRegistry
    {
        $managerRegistry = static::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $managerRegistry);

        return $managerRegistry;
    }

    private function readBackupFile(string $backupId): string
    {
        $encryptedContents = file_get_contents($this->backupFilePath($backupId));
        $this->assertIsString($encryptedContents);

        return $encryptedContents;
    }

    private function backupFilePath(string $backupId): string
    {
        return $this->backupsDirectory . '/' . $backupId . '.json.enc';
    }
}
