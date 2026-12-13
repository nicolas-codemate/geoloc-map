<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationRestoreStatus;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupRestorer;
use App\Service\ConfigurationBackupStore;
use App\Service\MapConfigurationExporter;
use App\Service\MapConfigurationImporter;
use App\Tests\Support\BufferedLogMessagesTrait;
use App\Tests\Support\ConfigurationBackupIdsTrait;
use App\Tests\Support\DeliveryVanMapTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;

class ConfigurationBackupRestorerTest extends KernelTestCase
{
    use BufferedLogMessagesTrait;
    use ConfigurationBackupIdsTrait;
    use DeliveryVanMapTrait;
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
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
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
            $this->listBackupIds($this->getStore()),
        );
    }

    public function testRestoringTheBeforeRestoreBackupBringsBackThePriorConfiguration(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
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

    public function testRestoreKeepsTheManualClosureOfTheMapsStillInTheBackup(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $deliveryVanBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $this->closeStoredMapManually('delivery_van', new DateTimeImmutable('2026-12-12 10:00:00'), null);
        $this->closeStoredMapManually('bike_fleet', new DateTimeImmutable('2026-12-12 10:00:00'), null);

        $restoreOutcome = $this->createRestorer()->restore($this->getStore()->readDecryptedContents($deliveryVanBackup->id));

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $mapManualClosureRepository = static::getContainer()->get(MapManualClosureRepository::class);
        $this->assertSame(['delivery_van'], array_keys($mapManualClosureRepository->findManualClosuresKeyedByMapName()));
    }

    public function testBeforeRestoreBackupIsNotWrittenWhenTheConfigurationEqualsTheNewestBackup(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $deliveryVanBackup = $this->recordBackup(ConfigurationBackupReason::Modification);

        $restoreOutcome = $this->createRestorer()->restore($this->getStore()->readDecryptedContents($deliveryVanBackup->id));

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertNotNull($restoreOutcome->beforeRestoreRecording);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreOutcome->beforeRestoreRecording->status);
        $this->assertEquals($deliveryVanBackup, $restoreOutcome->beforeRestoreRecording->backup);
        $this->assertNotNull($restoreOutcome->afterRestoreRecording);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreOutcome->afterRestoreRecording->status);
        $this->assertEquals($deliveryVanBackup, $restoreOutcome->afterRestoreRecording->backup);
        $this->assertSame([$deliveryVanBackup->id], $this->listBackupIds($this->getStore()));
    }

    public function testRestoringTheCurrentConfigurationTwiceKeepsTheOlderBackups(): void
    {
        $this->rebootKernelWithBackupRetentionCount('3');
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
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
        $this->assertSame([$newestBackup->id, $middleBackup->id, $oldestBackup->id], $this->listBackupIds($this->getStore()));
    }

    public function testOldestBackupIsRestoredWhenTheRetentionIsFull(): void
    {
        $this->rebootKernelWithBackupRetentionCount('2');
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $oldestBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $this->recordBackup(ConfigurationBackupReason::Modification);
        $oldestBackupContents = $this->getStore()->readDecryptedContents($oldestBackup->id);

        $restoreOutcome = $this->createRestorer()->restore($oldestBackupContents);

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertSame($oldestBackupContents, $this->getExporter()->exportAsJson());
        $this->assertSame(
            [$restoreOutcome->afterRestoreRecording?->backup?->id, $restoreOutcome->beforeRestoreRecording?->backup?->id],
            $this->listBackupIds($this->getStore()),
        );
        $this->assertNull($this->getStore()->find($oldestBackup->id));
    }

    public function testFailureWhileStoringGivesStorageFailedAndChangesNothing(): void
    {
        $this->storeMapConfigurations($this->readProjectJsonFile('tests/Fixtures/geoloc_test.json'));
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();
        $this->makeEveryFlushFailWithALostConnection();

        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationRestoreStatus::StorageFailed, $restoreOutcome->status);
        $this->assertNull($restoreOutcome->afterRestoreRecording);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame(
            ['Configuration restore failed, nothing was replaced: Doctrine\DBAL\Exception\ConnectionException < Doctrine\DBAL\Driver\PDO\Exception < PDOException'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
        $beforeRestoreBackup = $restoreOutcome->beforeRestoreRecording?->backup;
        $this->assertNotNull($beforeRestoreBackup);
        $this->assertSame([$beforeRestoreBackup->id], $this->listBackupIds($this->getStore()));
    }

    public function testStorageFailureLogsNoSqlParameterOfTheDriverMessage(): void
    {
        $this->storeMapConfigurations($this->readProjectJsonFile('tests/Fixtures/geoloc_test.json'));
        $this->makeEveryFlushFailWithALostConnection(sprintf(
            'An exception occurred while executing a query: INSERT INTO map_definition (name) VALUES (?) with params ["%s"]',
            self::SECRET_API_KEY,
        ));

        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationRestoreStatus::StorageFailed, $restoreOutcome->status);
        $errorMessages = $this->cleanLogMessages(LogLevel::ERROR);
        $this->assertCount(1, $errorMessages);
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $errorMessages[0]);
    }

    public function testFailedRestoreDeletesNoBackupBeyondTheRetention(): void
    {
        $this->rebootKernelWithBackupRetentionCount('2');
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $oldestBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'bike_fleet']]);
        $middleBackup = $this->recordBackup(ConfigurationBackupReason::Modification);
        $this->storeMapConfigurations([['mapName' => 'tram_line']]);
        $oldestBackupContents = $this->getStore()->readDecryptedContents($oldestBackup->id);
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();
        $this->makeEveryFlushFailWithALostConnection();

        $restoreOutcome = $this->createRestorer()->restore($oldestBackupContents);

        $this->assertSame(ConfigurationRestoreStatus::StorageFailed, $restoreOutcome->status);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $beforeRestoreBackup = $restoreOutcome->beforeRestoreRecording?->backup;
        $this->assertNotNull($beforeRestoreBackup);
        $this->assertSame([$beforeRestoreBackup->id, $middleBackup->id, $oldestBackup->id], $this->listBackupIds($this->getStore()));
    }

    public function testConfigurationChangedSinceTheFingerprintIsNotReplaced(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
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

    public function testConfigurationChangedSinceThePreviewIsNotReplacedAndNotBackedUp(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $restoreOutcome = $this->createRestorer()->restore(
            self::RESTORED_MAP_CONTENTS,
            expectedConfigurationFingerprint: 'fingerprint of the configuration shown in the preview',
        );

        $this->assertSame(ConfigurationRestoreStatus::ConfigurationChanged, $restoreOutcome->status);
        $this->assertNull($restoreOutcome->beforeRestoreRecording);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testConfigurationUnchangedSinceThePreviewIsReplaced(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $restoreOutcome = $this->createRestorer()->restore(
            self::RESTORED_MAP_CONTENTS,
            expectedConfigurationFingerprint: $this->computeStoredConfigurationFingerprint(),
        );

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testInvalidContentsAreRefusedAndChangeNothing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $restoreOutcome = $this->createRestorer()->restore('[{"mapName": "first_map"}, {"mapName": "second_map", "default_zoom_level": "far"}]');

        $this->assertSame(ConfigurationRestoreStatus::RefusedByValidation, $restoreOutcome->status);
        $this->assertNotSame([], $restoreOutcome->analysis->errors);
        $this->assertStringStartsWith('Carte « second_map » (2e du fichier), default_zoom_level', $restoreOutcome->analysis->errors[0]);
        $this->assertNull($restoreOutcome->beforeRestoreRecording);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testFailedBackupOfTheCurrentConfigurationRefusesTheRestore(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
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
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->alterStoredQueryParameters('Van');
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationRestoreStatus::RefusedUnreadableCurrentConfiguration, $restoreOutcome->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::UnreadableConfiguration, $restoreOutcome->beforeRestoreRecording?->status);
        $this->assertSame(['carte « delivery_van », objet « Van »'], $restoreOutcome->beforeRestoreRecording->unreadableObjectLabels);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testCurrentConfigurationThatCannotBeBackedUpIsReplacedWhenAllowed(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->alterStoredQueryParameters('Van');

        $restoreOutcome = $this->createRestorer()->restore(self::RESTORED_MAP_CONTENTS, allowRestoreWithoutBackupOfUnreadableConfiguration: true);

        $this->assertSame(ConfigurationRestoreStatus::Restored, $restoreOutcome->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::UnreadableConfiguration, $restoreOutcome->beforeRestoreRecording?->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $afterRestoreBackup = $restoreOutcome->afterRestoreRecording?->backup;
        $this->assertNotNull($afterRestoreBackup);
        $this->assertSame([$afterRestoreBackup->id], $this->listBackupIds($this->getStore()));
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
        $this->assertSame([$afterRestoreBackup->id], $this->listBackupIds($this->getStore()));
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

    private function rebootKernelWithBackupRetentionCount(string $backupRetentionCount): void
    {
        self::ensureKernelShutdown();
        $this->replaceBackupRetentionCountEnvironmentValue($backupRetentionCount);
        self::bootKernel();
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
}
