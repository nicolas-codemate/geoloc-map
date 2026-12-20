<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementStatus;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfigurationReplacer;
use App\Service\MapConfigurationExporter;
use App\Service\MapConfigurationImporter;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class AdministratorPasswordStaysOutOfTheConfigurationTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private string $storedHash;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([['mapName' => 'delivery_fleet'], ['mapName' => 'bike_fleet']]);
        $this->storedHash = self::hashAdminPassword();
        $this->storeAdministratorPasswordHash($this->storedHash);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testImportKeepsTheStoredHash(): void
    {
        $importer = $this->getService(MapConfigurationImporter::class);
        $importAnalysisResult = $importer->analyseFileContents('[{"mapName": "imported_map"}]');

        $importer->replaceConfiguration($importAnalysisResult, $this->computeStoredConfigurationFingerprint());

        $this->assertSame(['imported_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertStoredHashIsUnchanged();
    }

    public function testRestoreKeepsTheStoredHash(): void
    {
        $restoreResult = $this->getService(ConfigurationReplacer::class)->restore('[{"mapName": "restored_map"}]');

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $this->assertSame(['restored_map'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertStoredHashIsUnchanged();
    }

    public function testMapDeletionKeepsTheStoredHash(): void
    {
        $this->getService(MapDefinitionRepository::class)->deleteMapDefinition($this->fetchMapId('delivery_fleet'));

        $this->assertSame(['bike_fleet'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertStoredHashIsUnchanged();
    }

    public function testExportDoesNotHoldTheStoredHash(): void
    {
        $exportedConfiguration = $this->getService(MapConfigurationExporter::class)->exportAsJson();

        $this->assertStringContainsString('delivery_fleet', $exportedConfiguration);
        $this->assertStringNotContainsString($this->storedHash, $exportedConfiguration);
        $this->assertStringNotContainsString(json_encode($this->storedHash, JSON_THROW_ON_ERROR), $exportedConfiguration);
    }

    public function testBackupDoesNotHoldTheStoredHash(): void
    {
        $recordingResult = $this->getService(ConfigurationBackupRecorder::class)->record(ConfigurationBackupReason::Modification);
        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $recordingResult->status);
        $this->assertNotNull($recordingResult->backup);

        $backupContents = $this->getService(ConfigurationBackupStore::class)->readDecryptedContents($recordingResult->backup->id);

        $this->assertStringContainsString('delivery_fleet', $backupContents);
        $this->assertStringNotContainsString($this->storedHash, $backupContents);
        $this->assertStringNotContainsString(json_encode($this->storedHash, JSON_THROW_ON_ERROR), $backupContents);
    }

    private function assertStoredHashIsUnchanged(): void
    {
        $this->assertSame(
            [['id' => 1, 'password_hash' => $this->storedHash]],
            $this->getDatabaseConnection()->fetchAllAssociative('SELECT id, password_hash FROM administrator_password'),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $serviceClass
     *
     * @return T
     */
    private function getService(string $serviceClass): object
    {
        $service = static::getContainer()->get($serviceClass);
        $this->assertInstanceOf($serviceClass, $service);

        return $service;
    }
}
