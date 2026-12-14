<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Exception\UnreadableConfigurationExportException;
use App\Model\MapConfigurationImportPreview;
use App\Service\DatabaseMapConfigurationSource;
use App\Service\MapConfigurationExporter;
use App\Service\MapConfigurationImporter;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class StoredMapReadingConsistencyTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MAP_NAME = 'delivery_fleet';

    private const string SECRET_API_KEY = 'secret-api-key-consistency-6b1e90';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase();
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([[
            'mapName' => self::MAP_NAME,
            'objects' => [
                $this->buildObject('Van'),
                $this->buildObject('Truck'),
            ],
        ]]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testPublicMapExportAndImportPreviewReadTheSameStoredMap(): void
    {
        $publicPivotMapConfiguration = $this->getDatabaseMapConfigurationSource()->findByMapName(self::MAP_NAME);
        $exportedMapConfigurations = json_decode($this->getMapConfigurationExporter()->exportAsJson(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($publicPivotMapConfiguration, $exportedMapConfigurations[0]);
        $this->assertSame(['Van', 'Truck'], array_column($publicPivotMapConfiguration['objects'], 'name'));

        $preview = $this->previewExportedFile($exportedMapConfigurations);

        $this->assertSame([self::MAP_NAME], $preview->unchangedMapNames);
        $this->assertSame([], $preview->listModifiedMapNames());
        $this->assertSame([], $preview->notes);
    }

    public function testObjectThatCannotBeDecryptedIsSkippedByThePublicMapAndNamedByTheExportAndThePreview(): void
    {
        $exportedMapConfigurations = json_decode($this->getMapConfigurationExporter()->exportAsJson(), true, flags: JSON_THROW_ON_ERROR);
        $this->alterStoredQueryParameters('Truck');
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $publicPivotMapConfiguration = $this->getDatabaseMapConfigurationSource()->findByMapName(self::MAP_NAME);
        $this->assertSame(['Van'], array_column($publicPivotMapConfiguration['objects'], 'name'));

        try {
            $this->getMapConfigurationExporter()->exportAsJson();
            $this->fail('The export of an object that cannot be decrypted was not refused.');
        } catch (UnreadableConfigurationExportException $exception) {
            $this->assertSame(['carte « delivery_fleet », objet « Truck »'], $exception->unreadableObjectLabels);
            $this->assertStringNotContainsString(self::SECRET_API_KEY, $exception->getMessage());
        }

        $preview = $this->previewExportedFile($exportedMapConfigurations);

        $this->assertSame([self::MAP_NAME], $preview->listModifiedMapNames());
        $this->assertSame([], $preview->unchangedMapNames);
        $this->assertCount(1, $preview->notes);
        $this->assertStringContainsString('« Truck »', $preview->notes[0]);
        $this->assertStringNotContainsString(self::SECRET_API_KEY, $preview->notes[0]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildObject(string $geolocatedObjectName): array
    {
        return [
            'name' => $geolocatedObjectName,
            'url' => 'https://api.example.com/' . strtolower($geolocatedObjectName),
            'query_params' => ['api_key' => self::SECRET_API_KEY],
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ];
    }

    /**
     * @param list<array<string, mixed>> $mapConfigurations
     */
    private function previewExportedFile(array $mapConfigurations): MapConfigurationImportPreview
    {
        $importer = static::getContainer()->get(MapConfigurationImporter::class);
        $this->assertInstanceOf(MapConfigurationImporter::class, $importer);

        $importAnalysisResult = $importer->analyseDecodedConfiguration($mapConfigurations);
        $this->assertSame([], $importAnalysisResult->errors);

        return $importer->buildPreview($importAnalysisResult);
    }

    private function getDatabaseMapConfigurationSource(): DatabaseMapConfigurationSource
    {
        $databaseMapConfigurationSource = static::getContainer()->get(DatabaseMapConfigurationSource::class);
        $this->assertInstanceOf(DatabaseMapConfigurationSource::class, $databaseMapConfigurationSource);

        return $databaseMapConfigurationSource;
    }

    private function getMapConfigurationExporter(): MapConfigurationExporter
    {
        $mapConfigurationExporter = static::getContainer()->get(MapConfigurationExporter::class);
        $this->assertInstanceOf(MapConfigurationExporter::class, $mapConfigurationExporter);

        return $mapConfigurationExporter;
    }
}
