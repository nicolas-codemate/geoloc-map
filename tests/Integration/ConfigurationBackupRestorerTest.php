<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationRestoreStatus;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupRestorer;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationExporter;
use App\Service\MapConfigurationImporter;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use PDOException;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;

class ConfigurationBackupRestorerTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-restorer-3c8f15';

    private const string RESTORED_MAP_CONTENTS = '[{"mapName": "restored_map"}]';

    private string $backupsDirectory;

    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->backupsDirectory = $dataDirectory . '/backups';
        $this->logger = new BufferingLogger();
        $this->createDatabaseSchema(self::bootKernel());
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testRestoringThePreviousBackupGivesBackItsExactConfiguration(): void
    {
        $this->storeDeliveryVanMap();
        $deliveryVanBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $bikeFleetBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $deliveryVanContents = $this->getStore()->readDecryptedContents($deliveryVanBackup->id);

        $restoreOutcome = $this->createRestorer()->restore($deliveryVanContents);

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertSame($deliveryVanContents, $this->getExporter()->exportAsJson());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));

        $this->assertNotNull($restoreOutcome->beforeRestoreRecording);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreOutcome->beforeRestoreRecording->status);
        $this->assertEquals($bikeFleetBackup, $restoreOutcome->beforeRestoreRecording->backup);

        $this->assertNotNull($restoreOutcome->afterRestoreRecording);
        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $restoreOutcome->afterRestoreRecording->status);
        $afterRestoreBackup = $restoreOutcome->afterRestoreRecording->backup;
        $this->assertNotNull($afterRestoreBackup);
        $this->assertSame(ConfigurationBackupReason::Restore, $afterRestoreBackup->reason);
        $this->assertSame(
            [$afterRestoreBackup->id, $bikeFleetBackup->id, $deliveryVanBackup->id],
            $this->listBackupIds(),
        );
    }

    public function testRestoringTheBeforeRestoreBackupBringsBackThePriorConfiguration(): void
    {
        $this->storeDeliveryVanMap();
        $deliveryVanBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $configurationBeforeRestore = $this->getExporter()->exportAsJson();
        $firstRestoreOutcome = $this->createRestorer()->restore($this->getStore()->readDecryptedContents($deliveryVanBackup->id));
        $beforeRestoreBackup = $firstRestoreOutcome->beforeRestoreRecording?->backup;
        $this->assertNotNull($beforeRestoreBackup);

        $secondRestoreOutcome = $this->createRestorer()->restore($this->getStore()->readDecryptedContents($beforeRestoreBackup->id));

        $this->assertSame(ConfigurationRestoreStatus::Restored, $secondRestoreOutcome->status);
        $this->assertSame($configurationBeforeRestore, $this->getExporter()->exportAsJson());
        $this->assertSame(['delivery_van', 'bike_fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertStringContainsString(self::SECRET_API_KEY, $this->getExporter()->exportAsJson());
    }

    public function testBeforeRestoreBackupIsNotWrittenWhenTheConfigurationEqualsTheNewestBackup(): void
    {
        $this->storeDeliveryVanMap();
        $deliveryVanBackup = $this->recordBackup(ConfigurationBackupReason::Modification);

        $restoreOutcome = $this->createRestorer()->restore($this->getStore()->readDecryptedContents($deliveryVanBackup->id));

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertNotNull($restoreOutcome->beforeRestoreRecording);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreOutcome->beforeRestoreRecording->status);
        $this->assertEquals($deliveryVanBackup, $restoreOutcome->beforeRestoreRecording->backup);
        $this->assertNotNull($restoreOutcome->afterRestoreRecording);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreOutcome->afterRestoreRecording->status);
        $this->assertEquals($deliveryVanBackup, $restoreOutcome->afterRestoreRecording->backup);
        $this->assertSame([$deliveryVanBackup->id], $this->listBackupIds());
    }

    public function testRestoringTheCurrentConfigurationTwiceKeepsTheOlderBackups(): void
    {
        self::ensureKernelShutdown();
        $this->replaceBackupRetentionCountEnvironmentValue('3');
        self::bootKernel();
        $this->storeDeliveryVanMap();
        $oldestBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $middleBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'tram_line']]);
        $newestBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $newestBackupContents = $this->getStore()->readDecryptedContents($newestBackup->id);

        $firstRestoreOutcome = $this->createRestorer()->restore($newestBackupContents);
        $secondRestoreOutcome = $this->createRestorer()->restore($newestBackupContents);

        foreach ([$firstRestoreOutcome, $secondRestoreOutcome] as $restoreOutcome) {
            $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
            $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreOutcome->beforeRestoreRecording?->status);
            $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreOutcome->afterRestoreRecording?->status);
        }
        $this->assertSame([$newestBackup->id, $middleBackup->id, $oldestBackup->id], $this->listBackupIds());
    }

    public function testOldestBackupIsRestoredWhenTheRetentionIsFull(): void
    {
        self::ensureKernelShutdown();
        $this->replaceBackupRetentionCountEnvironmentValue('2');
        self::bootKernel();
        $this->storeDeliveryVanMap();
        $oldestBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $this->recordBackup(ConfigurationBackupReason::Modification);
        $oldestBackupContents = $this->getStore()->readDecryptedContents($oldestBackup->id);

        $restoreOutcome = $this->createRestorer()->restore($oldestBackupContents);

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertSame($oldestBackupContents, $this->getExporter()->exportAsJson());
        $this->assertSame(
            [$restoreOutcome->afterRestoreRecording?->backup?->id, $restoreOutcome->beforeRestoreRecording?->backup?->id],
            $this->listBackupIds(),
        );
        $this->assertNull($this->getStore()->find($oldestBackup->id));
    }

    public function testFailureWhileStoringGivesStorageFailedAndChangesNothing(): void
    {
        $this->storeMapConfigurations($this->readProjectJsonFile('tests/Fixtures/geoloc_test.json'));
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->getEventManager()->addEventListener(
            Events::onFlush,
            new class {
                public function onFlush(): void
                {
                    throw new ConnectionException(PdoDriverException::new(new PDOException('Simulated lost connection')), null);
                }
            },
        );

        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationRestoreStatus::StorageFailed, $restoreOutcome->status);
        $this->assertNull($restoreOutcome->afterRestoreRecording);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame(
            ['Configuration restore failed, nothing was replaced: Doctrine\DBAL\Exception\ConnectionException: An exception occurred in the driver: Simulated lost connection'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
        $beforeRestoreBackup = $restoreOutcome->beforeRestoreRecording?->backup;
        $this->assertNotNull($beforeRestoreBackup);
        $this->assertSame([$beforeRestoreBackup->id], $this->listBackupIds());
    }

    public function testFailedRestoreDeletesNoBackupBeyondTheRetention(): void
    {
        self::ensureKernelShutdown();
        $this->replaceBackupRetentionCountEnvironmentValue('2');
        self::bootKernel();
        $this->storeDeliveryVanMap();
        $oldestBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $middleBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'tram_line']]);
        $oldestBackupContents = $this->getStore()->readDecryptedContents($oldestBackup->id);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->getEventManager()->addEventListener(
            Events::onFlush,
            new class {
                public function onFlush(): void
                {
                    throw new ConnectionException(PdoDriverException::new(new PDOException('Simulated lost connection')), null);
                }
            },
        );

        $restoreOutcome = $this->createRestorer()->restore($oldestBackupContents);

        $this->assertSame(ConfigurationRestoreStatus::StorageFailed, $restoreOutcome->status);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $beforeRestoreBackup = $restoreOutcome->beforeRestoreRecording?->backup;
        $this->assertNotNull($beforeRestoreBackup);
        $this->assertNotNull($this->getStore()->find($oldestBackup->id));
        $this->assertSame([$beforeRestoreBackup->id, $middleBackup->id, $oldestBackup->id], $this->listBackupIds());
    }

    public function testConfigurationChangedSinceTheFingerprintIsNotReplaced(): void
    {
        $this->storeDeliveryVanMap();
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        $outdatedFingerprintRepository = new class (self::getManagerRegistry()) extends MapDefinitionRepository {
            public function computeConfigurationFingerprint(): string
            {
                return 'fingerprint of a configuration changed since';
            }
        };

        $restoreOutcome = $this->createRestorer($outdatedFingerprintRepository)->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationRestoreStatus::ConfigurationChanged, $restoreOutcome->status);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testInvalidContentsAreRefusedAndChangeNothing(): void
    {
        $this->storeDeliveryVanMap();
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $restoreOutcome = $this->createRestorer()->restore('[{"mapName": "first_map"}, {"mapName": "second_map", "default_zoom_level": "far"}]');

        $this->assertSame(ConfigurationRestoreStatus::RefusedByValidation, $restoreOutcome->status);
        $this->assertNotSame([], $restoreOutcome->analysis->errors);
        $this->assertStringStartsWith('cartes[1].default_zoom_level', $restoreOutcome->analysis->errors[0]);
        $this->assertNull($restoreOutcome->beforeRestoreRecording);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([], $this->listBackupIds());
    }

    public function testFailedBackupOfTheCurrentConfigurationRefusesTheRestore(): void
    {
        $this->storeDeliveryVanMap();
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        (new Filesystem())->dumpFile($this->backupsDirectory, 'not a directory');

        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationRestoreStatus::BeforeRestoreBackupFailed, $restoreOutcome->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::Failed, $restoreOutcome->beforeRestoreRecording?->status);
        $this->assertNull($restoreOutcome->afterRestoreRecording);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testCurrentConfigurationThatCannotBeBackedUpRefusesTheRestore(): void
    {
        $this->storeDeliveryVanMap();
        $this->alterStoredQueryParameters('Van');
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationRestoreStatus::RefusedUnreadableCurrentConfiguration, $restoreOutcome->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::UnreadableConfiguration, $restoreOutcome->beforeRestoreRecording?->status);
        $this->assertSame(['carte « delivery_van », objet « Van »'], $restoreOutcome->beforeRestoreRecording->unreadableObjectLabels);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds());
    }

    public function testCurrentConfigurationThatCannotBeBackedUpIsReplacedWhenAllowed(): void
    {
        $this->storeDeliveryVanMap();
        $this->alterStoredQueryParameters('Van');

        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS, allowRestoreWithoutBackupOfUnreadableConfiguration: true);

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::UnreadableConfiguration, $restoreOutcome->beforeRestoreRecording?->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $afterRestoreBackup = $restoreOutcome->afterRestoreRecording?->backup;
        $this->assertNotNull($afterRestoreBackup);
        $this->assertSame([$afterRestoreBackup->id], $this->listBackupIds());
    }

    public function testEmptyConfigurationIsReplacedWithoutABackupOfIt(): void
    {
        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::EmptyConfiguration, $restoreOutcome->beforeRestoreRecording?->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $afterRestoreBackup = $restoreOutcome->afterRestoreRecording?->backup;
        $this->assertNotNull($afterRestoreBackup);
        $this->assertSame(ConfigurationBackupReason::Restore, $afterRestoreBackup->reason);
        $this->assertSame([$afterRestoreBackup->id], $this->listBackupIds());
    }

    private function createRestorer(?MapDefinitionRepository $mapDefinitionRepository = null): ConfigurationBackupRestorer
    {
        $container = static::getContainer();
        $importer = $container->get(MapConfigurationImporter::class);
        $this->assertInstanceOf(MapConfigurationImporter::class, $importer);
        $mapDefinitionRepository ??= $container->get(MapDefinitionRepository::class);
        $this->assertInstanceOf(MapDefinitionRepository::class, $mapDefinitionRepository);

        return new ConfigurationBackupRestorer($importer, $mapDefinitionRepository, $this->getRecorder(), $this->logger);
    }

    private function recordBackup(ConfigurationBackupReason $reason): ConfigurationBackup
    {
        $recording = $this->getRecorder()->record($reason);
        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recording->status);
        $this->assertNotNull($recording->backup);

        return $recording->backup;
    }

    private function getRecorder(): ConfigurationBackupRecorder
    {
        $recorder = static::getContainer()->get(ConfigurationBackupRecorder::class);
        $this->assertInstanceOf(ConfigurationBackupRecorder::class, $recorder);

        return $recorder;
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

    private static function getManagerRegistry(): ManagerRegistry
    {
        $managerRegistry = static::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $managerRegistry);

        return $managerRegistry;
    }

    private function storeDeliveryVanMap(): void
    {
        $this->storeMapConfigurations([[
            'mapName' => 'delivery_van',
            'objects' => [
                ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_API_KEY], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
        ]]);
    }

    /**
     * @return list<string> newest first
     */
    private function listBackupIds(): array
    {
        return array_map(
            static fn (ConfigurationBackup $backup): string => $backup->id,
            $this->getStore()->list(),
        );
    }

    /**
     * @return list<string>
     */
    private function cleanLogMessages(string $logLevel): array
    {
        $logMessages = [];
        foreach ($this->logger->cleanLogs() as [$loggedLevel, $loggedMessage]) {
            if ($loggedLevel === $logLevel) {
                $logMessages[] = $loggedMessage;
            }
        }

        return $logMessages;
    }
}
