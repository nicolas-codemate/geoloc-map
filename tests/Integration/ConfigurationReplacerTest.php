<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementStatus;
use App\Model\ConfigurationBackup;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfigurationReplacer;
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

class ConfigurationReplacerTest extends KernelTestCase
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

        $restoreResult = $this->createReplacer()->restore($deliveryVanContents);

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $this->assertSame($deliveryVanContents, $this->getExporter()->exportAsJson());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));

        $this->assertNotNull($restoreResult->beforeReplacementRecordingResult);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreResult->beforeReplacementRecordingResult->status);
        $this->assertEquals($bikeFleetBackup, $restoreResult->beforeReplacementRecordingResult->backup);

        $this->assertNotNull($restoreResult->afterReplacementRecordingResult);
        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $restoreResult->afterReplacementRecordingResult->status);
        $afterRestoreBackup = $restoreResult->afterReplacementRecordingResult->backup;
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
        $firstRestoreResult = $this->createReplacer()->restore($this->getStore()->readDecryptedContents($deliveryVanBackup->id));
        $beforeRestoreBackup = $firstRestoreResult->beforeReplacementRecordingResult?->backup;
        $this->assertNotNull($beforeRestoreBackup);

        $secondRestoreResult = $this->createReplacer()->restore($this->getStore()->readDecryptedContents($beforeRestoreBackup->id));

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $secondRestoreResult->status);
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

        $restoreResult = $this->createReplacer()->restore($this->getStore()->readDecryptedContents($deliveryVanBackup->id));

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $mapManualClosureRepository = static::getContainer()->get(MapManualClosureRepository::class);
        $this->assertSame(['delivery_van'], array_keys($mapManualClosureRepository->findManualClosuresKeyedByMapName()));
    }

    public function testBeforeRestoreBackupIsNotWrittenWhenTheConfigurationEqualsTheNewestBackup(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $deliveryVanBackup = $this->recordBackup(ConfigurationBackupReason::Modification);

        $restoreResult = $this->createReplacer()->restore($this->getStore()->readDecryptedContents($deliveryVanBackup->id));

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $this->assertNotNull($restoreResult->beforeReplacementRecordingResult);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreResult->beforeReplacementRecordingResult->status);
        $this->assertEquals($deliveryVanBackup, $restoreResult->beforeReplacementRecordingResult->backup);
        $this->assertNotNull($restoreResult->afterReplacementRecordingResult);
        $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreResult->afterReplacementRecordingResult->status);
        $this->assertEquals($deliveryVanBackup, $restoreResult->afterReplacementRecordingResult->backup);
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

        $firstRestoreResult = $this->createReplacer()->restore($newestBackupContents);
        $secondRestoreResult = $this->createReplacer()->restore($newestBackupContents);

        foreach ([$firstRestoreResult, $secondRestoreResult] as $restoreResult) {
            $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
            $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreResult->beforeReplacementRecordingResult?->status);
            $this->assertSame(ConfigurationBackupRecordingStatus::IdenticalToNewest, $restoreResult->afterReplacementRecordingResult?->status);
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

        $restoreResult = $this->createReplacer()->restore($oldestBackupContents);

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $this->assertSame($oldestBackupContents, $this->getExporter()->exportAsJson());
        $this->assertSame(
            [$restoreResult->afterReplacementRecordingResult?->backup?->id, $restoreResult->beforeReplacementRecordingResult?->backup?->id],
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

        $restoreResult = $this->createReplacer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationReplacementStatus::StorageFailed, $restoreResult->status);
        $this->assertNull($restoreResult->afterReplacementRecordingResult);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame(
            ['Configuration restore failed, nothing was replaced: Doctrine\DBAL\Exception\ConnectionException < Doctrine\DBAL\Driver\PDO\Exception < PDOException'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
        $beforeRestoreBackup = $restoreResult->beforeReplacementRecordingResult?->backup;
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

        $restoreResult = $this->createReplacer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationReplacementStatus::StorageFailed, $restoreResult->status);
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

        $restoreResult = $this->createReplacer()->restore($oldestBackupContents);

        $this->assertSame(ConfigurationReplacementStatus::StorageFailed, $restoreResult->status);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $beforeRestoreBackup = $restoreResult->beforeReplacementRecordingResult?->backup;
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

        $restoreResult = $this->createReplacer($outdatedFingerprintRepository)->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationReplacementStatus::ConfigurationChanged, $restoreResult->status);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testConfigurationChangedSinceThePreviewIsNotReplacedAndNotBackedUp(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $restoreResult = $this->createReplacer()->restore(
            self::RESTORED_MAP_CONTENTS,
            expectedConfigurationFingerprint: 'fingerprint of the configuration shown in the preview',
        );

        $this->assertSame(ConfigurationReplacementStatus::ConfigurationChanged, $restoreResult->status);
        $this->assertNull($restoreResult->beforeReplacementRecordingResult);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testConfigurationUnchangedSinceThePreviewIsReplaced(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $restoreResult = $this->createReplacer()->restore(
            self::RESTORED_MAP_CONTENTS,
            expectedConfigurationFingerprint: $this->computeStoredConfigurationFingerprint(),
        );

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testInvalidContentsAreRefusedAndChangeNothing(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $rowCountsBeforeRestore = $this->countConfigurationRows();

        $restoreResult = $this->createReplacer()->restore('[{"mapName": "first_map"}, {"mapName": "second_map", "default_zoom_level": "far"}]');

        $this->assertSame(ConfigurationReplacementStatus::RefusedByValidation, $restoreResult->status);
        $this->assertNotSame([], $restoreResult->analysisResult->errors);
        $this->assertStringStartsWith('Carte « second_map » (2e du fichier), default_zoom_level', $restoreResult->analysisResult->errors[0]);
        $this->assertNull($restoreResult->beforeReplacementRecordingResult);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testFailedBackupOfTheCurrentConfigurationRefusesTheRestore(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $rowCountsBeforeRestore = $this->countConfigurationRows();
        (new Filesystem())->dumpFile($this->backupsDirectory, 'not a directory');

        $restoreResult = $this->createReplacer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationReplacementStatus::BeforeReplacementBackupFailed, $restoreResult->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::Failed, $restoreResult->beforeReplacementRecordingResult?->status);
        $this->assertNull($restoreResult->afterReplacementRecordingResult);
        $this->assertSame($rowCountsBeforeRestore, $this->countConfigurationRows());
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testCurrentConfigurationThatCannotBeBackedUpRefusesTheRestore(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->alterStoredQueryParameters('Van');
        $fingerprintBeforeRestore = $this->computeStoredConfigurationFingerprint();

        $restoreResult = $this->createReplacer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationReplacementStatus::RefusedUnreadableCurrentConfiguration, $restoreResult->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::UnreadableConfiguration, $restoreResult->beforeReplacementRecordingResult?->status);
        $this->assertSame(['carte « delivery_van », objet « Van »'], $restoreResult->beforeReplacementRecordingResult->unreadableObjectLabels);
        $this->assertSame($fingerprintBeforeRestore, $this->computeStoredConfigurationFingerprint());
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testCurrentConfigurationThatCannotBeBackedUpIsReplacedWhenAllowed(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->alterStoredQueryParameters('Van');

        $restoreResult = $this->createReplacer()->restore(self::RESTORED_MAP_CONTENTS, allowRestoreWithoutBackupOfUnreadableConfiguration: true);

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::UnreadableConfiguration, $restoreResult->beforeReplacementRecordingResult?->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $afterRestoreBackup = $restoreResult->afterReplacementRecordingResult?->backup;
        $this->assertNotNull($afterRestoreBackup);
        $this->assertSame([$afterRestoreBackup->id], $this->listBackupIds($this->getStore()));
    }

    public function testEmptyConfigurationIsReplacedWithoutABackupOfIt(): void
    {
        $restoreResult = $this->createReplacer()->restore(self::RESTORED_MAP_CONTENTS);

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::EmptyConfiguration, $restoreResult->beforeReplacementRecordingResult?->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $afterRestoreBackup = $restoreResult->afterReplacementRecordingResult?->backup;
        $this->assertNotNull($afterRestoreBackup);
        $this->assertSame(ConfigurationBackupReason::Restore, $afterRestoreBackup->reason);
        $this->assertSame([$afterRestoreBackup->id], $this->listBackupIds($this->getStore()));
    }

    public function testImportWritesOneBeforeImportBackupAndOneImportBackup(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $importResult = $this->createReplacer()->import(self::RESTORED_MAP_CONTENTS, $this->computeStoredConfigurationFingerprint());

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $importResult->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $beforeImportBackup = $importResult->beforeReplacementRecordingResult?->backup;
        $afterImportBackup = $importResult->afterReplacementRecordingResult?->backup;
        $this->assertNotNull($beforeImportBackup);
        $this->assertNotNull($afterImportBackup);
        $this->assertSame(ConfigurationBackupReason::BeforeImport, $beforeImportBackup->reason);
        $this->assertSame(ConfigurationBackupReason::Import, $afterImportBackup->reason);
        $this->assertSame([$afterImportBackup->id, $beforeImportBackup->id], $this->listBackupIds($this->getStore()));
    }

    public function testImportGoesOnWhenTheCurrentConfigurationCannotBeBackedUp(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        $this->alterStoredQueryParameters('Van');

        $importResult = $this->createReplacer()->import(self::RESTORED_MAP_CONTENTS, $this->computeStoredConfigurationFingerprint());

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $importResult->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::UnreadableConfiguration, $importResult->beforeReplacementRecordingResult?->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testImportGoesOnWhenTheBeforeImportBackupFails(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);
        (new Filesystem())->dumpFile($this->backupsDirectory, 'not a directory');

        $importResult = $this->createReplacer()->import(self::RESTORED_MAP_CONTENTS, $this->computeStoredConfigurationFingerprint());

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $importResult->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::Failed, $importResult->beforeReplacementRecordingResult?->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testImportOfAStalePreviewIsNotReplacedAndNotBackedUp(): void
    {
        $this->storeDeliveryVanMap(self::SECRET_API_KEY);

        $importResult = $this->createReplacer()->import(self::RESTORED_MAP_CONTENTS, 'fingerprint of the configuration shown in the preview');

        $this->assertSame(ConfigurationReplacementStatus::ConfigurationChanged, $importResult->status);
        $this->assertNull($importResult->beforeReplacementRecordingResult);
        $this->assertSame(['delivery_van'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->listBackupIds($this->getStore()));
    }

    public function testImportStorageFailureLogsTheImportMessageWithoutTheDriverMessage(): void
    {
        $this->storeMapConfigurations($this->readProjectJsonFile('tests/Fixtures/geoloc_test.json'));
        $this->makeEveryFlushFailWithALostConnection(sprintf(
            'An exception occurred while executing a query: INSERT INTO map_definition (name) VALUES (?) with params ["%s"]',
            self::SECRET_API_KEY,
        ));

        $importResult = $this->createReplacer()->import(self::RESTORED_MAP_CONTENTS, $this->computeStoredConfigurationFingerprint());

        $this->assertSame(ConfigurationReplacementStatus::StorageFailed, $importResult->status);
        $this->assertSame(
            ['Configuration import failed, nothing was replaced: Doctrine\DBAL\Exception\ConnectionException < Doctrine\DBAL\Driver\PDO\Exception < PDOException'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    private function createReplacer(?MapDefinitionRepository $mapDefinitionRepository = null): ConfigurationReplacer
    {
        $container = static::getContainer();
        $importer = $container->get(MapConfigurationImporter::class);
        $this->assertInstanceOf(MapConfigurationImporter::class, $importer);
        $mapDefinitionRepository ??= $container->get(MapDefinitionRepository::class);
        $this->assertInstanceOf(MapDefinitionRepository::class, $mapDefinitionRepository);

        return new ConfigurationReplacer($importer, $mapDefinitionRepository, $this->getRecorder(), $this->logger);
    }

    private function rebootKernelWithBackupRetentionCount(string $backupRetentionCount): void
    {
        self::ensureKernelShutdown();
        $this->replaceBackupRetentionCountEnvironmentValue($backupRetentionCount);
        self::bootKernel();
    }

    private function recordBackup(ConfigurationBackupReason $reason): ConfigurationBackup
    {
        $recordingResult = $this->getRecorder()->record($reason);
        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recordingResult->status);
        $this->assertNotNull($recordingResult->backup);

        return $recordingResult->backup;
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
