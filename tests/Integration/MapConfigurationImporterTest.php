<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\DependencyInjection\SmartJsonEnvVarProcessor;
use App\Exception\StaleConfigurationImportException;
use App\Form\ConfigurationImportType;
use App\Model\MapConfigurationImportPreview;
use App\Model\PivotMessages;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\GeolocatedObjectDefinitionLoader;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Service\MapConfigurationChangeDescriber;
use App\Service\MapConfigurationExporter;
use App\Service\MapConfigurationImporter;
use App\Service\MapDefinitionConverter;
use App\Service\PivotMapConfigurationValidator;
use App\Service\StoredMapPivotReader;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

class MapConfigurationImporterTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_API_KEY = 'secret-api-key-import-8e3d51';

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exampleFileProvider(): iterable
    {
        yield 'test fixture' => ['tests/Fixtures/geoloc_test.json'];
        yield 'acceptance example' => ['geoloc.example.json'];
        yield 'example with several time slots' => ['GEOLOC_OBJECTS.example.json'];
    }

    #[DataProvider('exampleFileProvider')]
    public function testExportOfAnImportedFileIsStableAndServesTheSameMaps(string $exampleFileRelativePath): void
    {
        $exampleFileContents = $this->readProjectFile($exampleFileRelativePath);
        $importer = $this->createImporter();
        $exporter = $this->createExporter();

        $this->importFileContents($importer, $exampleFileContents);
        $firstExport = $exporter->exportAsJson();
        $this->importFileContents($importer, $firstExport);
        $secondExport = $exporter->exportAsJson();

        $this->assertSame($firstExport, $secondExport);

        $originalMapConfigurations = json_decode($exampleFileContents, true, flags: JSON_THROW_ON_ERROR);
        $exportedMapConfigurations = json_decode($firstExport, true, flags: JSON_THROW_ON_ERROR);
        $originalMapConfigBuilder = $this->createMapConfigBuilder($originalMapConfigurations);
        $exportedMapConfigBuilder = $this->createMapConfigBuilder($exportedMapConfigurations);
        foreach (array_column($originalMapConfigurations, 'mapName') as $mapName) {
            $this->assertEquals(
                $originalMapConfigBuilder->buildMapConfig($mapName),
                $exportedMapConfigBuilder->buildMapConfig($mapName),
                sprintf('Map "%s" is not served the same from the export', $mapName),
            );
        }

        $exportFilePath = $this->dataDirectory . '/exported-configuration.json';
        file_put_contents($exportFilePath, $firstExport);
        $smartJsonEnvVarProcessor = new SmartJsonEnvVarProcessor(static::getContainer()->getParameter('kernel.project_dir'));
        $exportReadAsGeolocObjects = $smartJsonEnvVarProcessor->getEnv('smart_json', 'GEOLOC_OBJECTS', static fn(): string => $exportFilePath);
        $this->assertSame($exportedMapConfigurations, $exportReadAsGeolocObjects);
    }

    public function testLastKnownPositionMaxAgeSurvivesTheRoundTripThroughTheBase(): void
    {
        $importer = $this->createImporter();
        $exporter = $this->createExporter();
        $mapConfigurations = [
            ['mapName' => 'twenty_minutes', 'last_known_position_max_age' => 1200, 'objects' => []],
            ['mapName' => 'no_last_known_position', 'last_known_position_max_age' => 0, 'objects' => []],
            ['mapName' => 'default_duration', 'objects' => []],
        ];

        $this->importFileContents($importer, json_encode($mapConfigurations, JSON_THROW_ON_ERROR));
        $exportedMapConfigurations = json_decode($exporter->exportAsJson(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(
            [1200, 0, 600],
            array_column($exportedMapConfigurations, 'last_known_position_max_age'),
        );
    }

    public function testInvalidFileLeavesThePopulatedBaseUntouched(): void
    {
        $this->storeMapConfigurations($this->readProjectJsonFile('tests/Fixtures/geoloc_test.json'));
        $rowCountsBeforeImport = $this->countConfigurationRows();
        $invalidFileContents = json_encode([
            ['mapName' => 'first_map'],
            ['mapName' => 'second_map', 'time_ranges' => [['days' => ['Monday', 'Tuesday', 'Mondy'], 'startTime' => '08:00', 'endTime' => '18:00']]],
        ], JSON_THROW_ON_ERROR);
        $importer = $this->createImporter();

        $importAnalysisResult = $importer->analyseFileContents($invalidFileContents);

        $this->assertSame(["Carte « second_map » (2e du fichier), time_ranges[0].days[2] : « Mondy » n'est pas un jour reconnu."], $importAnalysisResult->errors);
        $this->assertSame([], $importAnalysisResult->normalizedMapConfigurations);

        try {
            $importer->buildPreview($importAnalysisResult);
            $this->fail('An analysis with errors was previewed.');
        } catch (LogicException) {
        }

        try {
            $importer->replaceConfiguration($importAnalysisResult, $this->computeStoredConfigurationFingerprint());
            $this->fail('An analysis with errors replaced the configuration.');
        } catch (LogicException) {
        }

        $this->assertSame($rowCountsBeforeImport, $this->countConfigurationRows());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableFileProvider(): iterable
    {
        yield 'empty list' => ['[]', 'fichier : Le fichier ne contient aucune carte.'];
        yield 'root object' => ['{"mapName": "x"}', 'fichier : La racine du fichier doit être un tableau de cartes.'];
        yield 'UTF-8 with a byte order mark' => [
            "\xEF\xBB\xBF[{\"mapName\": \"x\"}]",
            "fichier : Le fichier doit être encodé en UTF-8 sans marque d'ordre des octets (BOM) : enregistrez-le de nouveau en UTF-8.",
        ];
        yield 'UTF-16LE with a byte order mark' => [
            "\xFF\xFE[\x00]\x00",
            "fichier : Le fichier doit être encodé en UTF-8 sans marque d'ordre des octets (BOM) : enregistrez-le de nouveau en UTF-8.",
        ];
        yield 'UTF-16BE with a byte order mark' => [
            "\xFE\xFF\x00[\x00]",
            "fichier : Le fichier doit être encodé en UTF-8 sans marque d'ordre des octets (BOM) : enregistrez-le de nouveau en UTF-8.",
        ];
    }

    #[DataProvider('unreadableFileProvider')]
    public function testUnreadableFileGivesOneClearMessage(string $fileContents, string $expectedError): void
    {
        $importAnalysisResult = $this->createImporter()->analyseFileContents($fileContents);

        $this->assertSame([$expectedError], $importAnalysisResult->errors);
        $this->assertTrue($importAnalysisResult->hasErrors());
        $this->assertSame([], $importAnalysisResult->normalizedMapConfigurations);
    }

    #[DataProvider('unreadableFileProvider')]
    public function testUnreadableBackupGivesTheSameMessageAsAnUnreadableFile(string $fileContents, string $expectedError): void
    {
        $backupAnalysisResult = $this->createImporter()->analyseBackupContents($fileContents);

        $this->assertSame([$expectedError], $backupAnalysisResult->errors);
        $this->assertSame([], $backupAnalysisResult->normalizedMapConfigurations);
    }

    public function testMalformedBackupGivesTheSameMessageAsAMalformedFile(): void
    {
        $importer = $this->createImporter();

        $this->assertSame(
            $importer->analyseFileContents('[{"mapName": ')->errors,
            $importer->analyseBackupContents('[{"mapName": ')->errors,
        );
    }

    public function testBackupHoldingAValueJsonModeKeepsIsAnalysedWithAWarningWhereTheImportRefusesIt(): void
    {
        $fileContents = '[{"mapName": "delivery_fleet", "refresh_interval": 1500, "objects": []}]';
        $importer = $this->createImporter();

        $importAnalysisResult = $importer->analyseFileContents($fileContents);
        $backupAnalysisResult = $importer->analyseBackupContents($fileContents);

        $this->assertTrue($importAnalysisResult->hasErrors());
        $this->assertFalse($backupAnalysisResult->hasErrors());
        $this->assertSame(1500, $backupAnalysisResult->normalizedMapConfigurations[0]['refresh_interval']);
        $this->assertStringContainsString(PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE, implode(' ', $backupAnalysisResult->warnings));
        $this->assertSame(
            $backupAnalysisResult->normalizedMapConfigurations,
            $importer->analyseDecodedBackup(json_decode($fileContents, true, flags: JSON_THROW_ON_ERROR))->normalizedMapConfigurations,
        );
    }

    public function testMalformedJsonGivesOneFrenchMessageWithThePositionOfTheSyntaxErrorWhenPhpGivesIt(): void
    {
        $importAnalysisResult = $this->createImporter()->analyseFileContents('[{"mapName": ');

        $this->assertCount(1, $importAnalysisResult->errors);
        $this->assertMatchesRegularExpression(
            '/^' . preg_quote("fichier\u{202F}: Le fichier n'est pas un JSON valide\u{202F}: erreur de syntaxe", '/') . '( à la ligne 1, colonne 14)?\.$/u',
            $importAnalysisResult->errors[0],
        );
        $this->assertSame([], $importAnalysisResult->normalizedMapConfigurations);
    }

    public function testJsonWithInvalidUtf8GivesAFrenchMessageWithThePositionOfTheByteWhenPhpGivesIt(): void
    {
        $importAnalysisResult = $this->createImporter()->analyseFileContents("[\"\xB1\"]");

        $this->assertCount(1, $importAnalysisResult->errors);
        $this->assertMatchesRegularExpression(
            '/^' . preg_quote("fichier\u{202F}: Le fichier n'est pas un JSON valide\u{202F}: caractères qui ne sont pas en UTF-8", '/') . '( à la ligne 1, colonne 2)?\.$/u',
            $importAnalysisResult->errors[0],
        );
    }

    public function testFileLargerThanTheUploadLimitIsRead(): void
    {
        $validFileContents = '[{"mapName": "map_of_a_large_file"}]';
        $paddedFileContents = str_pad($validFileContents, ConfigurationImportType::MAXIMUM_FILE_SIZE_IN_BYTES + 1);

        $importAnalysisResult = $this->createImporter()->analyseFileContents($paddedFileContents);

        $this->assertSame([], $importAnalysisResult->errors);
        $this->assertSame('map_of_a_large_file', $importAnalysisResult->normalizedMapConfigurations[0]['mapName']);
    }

    public function testLegacyStartAndEndKeysGiveTheDedicatedWarning(): void
    {
        $importAnalysisResult = $this->createImporter()->analyseFileContents(json_encode([
            ['mapName' => 'map_with_legacy_keys', 'time_ranges' => [['days' => ['Monday'], 'start' => '08:00', 'end' => '18:00']]],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame([], $importAnalysisResult->errors);
        $this->assertContains(
            "Carte « map_with_legacy_keys » (1re du fichier), time_ranges[0] : les clés « start » et « end » sont ignorées : utilisez « startTime » et « endTime » (erreur d'une ancienne version du fichier d'exemple).",
            $importAnalysisResult->warnings,
        );
    }

    public function testImportedQueryParametersAreStoredEncrypted(): void
    {
        $this->importFileContents($this->createImporter(), json_encode([[
            'mapName' => 'delivery_van',
            'objects' => [[
                'name' => 'Van',
                'url' => 'https://api.example.com/van',
                'query_params' => ['api_key' => self::SECRET_API_KEY],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ]],
        ]], JSON_THROW_ON_ERROR));

        $rawQueryParameters = $this->getDatabaseConnection()->fetchOne("SELECT query_parameters FROM geolocated_object_definition WHERE name = 'Van'");
        $this->assertIsString($rawQueryParameters);
        $this->assertFalse(json_validate($rawQueryParameters));
        $this->assertDatabaseFilesHoldTheMapNameButNoSecret('delivery_van');
    }

    public function testPreviewListsAddedModifiedDeletedAndUnchangedMaps(): void
    {
        $this->storeMapConfigurations([
            ['mapName' => 'map_a'],
            ['mapName' => 'map_b', 'default_zoom_level' => 10],
            ['mapName' => 'map_c', 'custom_message' => 'Fermé'],
        ]);

        $preview = $this->previewFileContents($this->createImporter(), json_encode([
            ['mapName' => 'map_b', 'default_zoom_level' => 14],
            ['mapName' => 'map_c', 'custom_message' => 'Fermé'],
            ['mapName' => 'map_d'],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(['map_d'], $preview->addedMapNames);
        $this->assertSame(['map_b'], $preview->listModifiedMapNames());
        $this->assertSame(['niveau de zoom par défaut : 10 → 14'], $preview->modifiedMaps[0]->changeDescriptions);
        $this->assertSame(['map_a'], $preview->deletedMapNames);
        $this->assertSame(['map_c'], $preview->unchangedMapNames);
        $this->assertSame([], $preview->notes);
    }

    public function testExportOfAnObjectStoredWithEmptyQueryParametersIsPreviewedAsUnchanged(): void
    {
        $this->storeMapConfigurations([[
            'mapName' => 'delivery_van',
            'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => [], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng']],
        ]]);

        $preview = $this->previewFileContents($this->createImporter(), $this->createExporter()->exportAsJson());

        $this->assertSame([], $preview->listModifiedMapNames());
        $this->assertSame(['delivery_van'], $preview->unchangedMapNames);
    }

    public function testDefaultCoordinatesAreRoundedToSevenDecimalsWithoutErrorNorWarning(): void
    {
        $importer = $this->createImporter();
        $importAnalysisResult = $importer->analyseFileContents(json_encode([
            [
                'mapName' => 'fleet',
                'default_latitude' => 48.123456789,
                'default_longitude' => 2.987654321,
                'default_zoom_level' => 12,
                'refresh_interval' => 5000,
                'last_known_position_max_age' => 600,
                'objects' => [],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame([], $importAnalysisResult->errors);
        $this->assertSame([], $importAnalysisResult->warnings);

        $importer->replaceConfiguration($importAnalysisResult, $this->computeStoredConfigurationFingerprint());

        $storedCoordinates = $this->getDatabaseConnection()->fetchAssociative("SELECT default_latitude, default_longitude FROM map_definition WHERE name = 'fleet'");
        $this->assertIsArray($storedCoordinates);
        $this->assertSame([48.1234568, 2.9876543], [(float) $storedCoordinates['default_latitude'], (float) $storedCoordinates['default_longitude']]);
    }

    public function testFileWithMoreThanSevenDecimalsIsPreviewedAsUnchangedOverTheStoredRoundedMap(): void
    {
        $this->storeMapConfigurations([['mapName' => 'fleet', 'default_latitude' => 48.1234568, 'default_longitude' => 2.9876543]]);
        $importer = $this->createImporter();
        $exporter = $this->createExporter();

        $preview = $this->previewFileContents($importer, json_encode([
            ['mapName' => 'fleet', 'default_latitude' => 48.123456789, 'default_longitude' => 2.987654321],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame([], $preview->listModifiedMapNames());
        $this->assertSame(['fleet'], $preview->unchangedMapNames);

        $firstExport = $exporter->exportAsJson();
        $this->importFileContents($importer, $firstExport);

        $this->assertSame($firstExport, $exporter->exportAsJson());
    }

    public function testMapNamesDifferingByCaseAreNotTheSameMap(): void
    {
        $this->storeMapConfigurations([['mapName' => 'my_car']]);

        $preview = $this->previewFileContents($this->createImporter(), '[{"mapName": "My_Car"}]');

        $this->assertSame(['My_Car'], $preview->addedMapNames);
        $this->assertSame(['my_car'], $preview->deletedMapNames);
    }

    public function testStoredObjectThatCannotBeDecryptedCountsAsModifiedAndIsReplaced(): void
    {
        $deliveryVanMap = [
            'mapName' => 'delivery_van',
            'objects' => [[
                'name' => 'Van',
                'url' => 'https://api.example.com/van',
                'query_params' => ['api_key' => self::SECRET_API_KEY],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ]],
        ];
        $this->storeMapConfigurations([$deliveryVanMap]);
        $this->alterStoredQueryParameters('Van');
        $importer = $this->createImporter();

        $importAnalysisResult = $importer->analyseFileContents(json_encode([$deliveryVanMap], JSON_THROW_ON_ERROR));

        $preview = $importer->buildPreview($importAnalysisResult);
        $this->assertSame(['delivery_van'], $preview->listModifiedMapNames());
        $this->assertSame([], $preview->modifiedMaps[0]->changeDescriptions);
        $this->assertSame(
            ["carte « delivery_van » : l'objet « Van » ne peut pas être déchiffré, la carte est comptée comme modifiée."],
            $preview->notes,
        );
        $this->assertSame(['carte « delivery_van », objet « Van »'], $preview->unreadableStoredObjectLabels);
        $this->assertTrue($preview->holdsUnreadableStoredObjects());

        $importer->replaceConfiguration($importAnalysisResult, $preview->configurationFingerprint);

        $this->assertStringContainsString(self::SECRET_API_KEY, $this->createExporter()->exportAsJson());
    }

    public function testPreviewListsTheUnreadableObjectsOfAMapTheFileDeletes(): void
    {
        $this->storeMapConfigurations([
            ['mapName' => 'map_a'],
            [
                'mapName' => 'delivery_van',
                'objects' => [[
                    'name' => 'Van',
                    'url' => 'https://api.example.com/van',
                    'query_params' => ['api_key' => self::SECRET_API_KEY],
                    'latitude_json_path' => 'lat',
                    'longitude_json_path' => 'lng',
                ]],
            ],
        ]);
        $this->alterStoredQueryParameters('Van');

        $preview = $this->previewFileContents($this->createImporter(), '[{"mapName": "map_a"}]');

        $this->assertSame(['delivery_van'], $preview->deletedMapNames);
        $this->assertSame(['carte « delivery_van », objet « Van »'], $preview->unreadableStoredObjectLabels);
        $this->assertTrue($preview->holdsUnreadableStoredObjects());
    }

    public function testPreviewListsNoUnreadableObjectWhenEveryStoredObjectIsReadable(): void
    {
        $this->storeMapConfigurations([['mapName' => 'map_a', 'objects' => [$this->buildHttpObject('Van')]]]);

        $preview = $this->previewFileContents($this->createImporter(), '[{"mapName": "map_a"}]');

        $this->assertSame([], $preview->unreadableStoredObjectLabels);
        $this->assertFalse($preview->holdsUnreadableStoredObjects());
    }

    public function testReplacementDeletesEveryMapAndStoresTheFileInItsOrder(): void
    {
        $this->storeMapConfigurations([['mapName' => 'map_a'], ['mapName' => 'map_b']]);

        $this->importFileContents($this->createImporter(), '[{"mapName": "map_z"}, {"mapName": "map_b"}, {"mapName": "map_c"}]');

        $this->assertSame(
            ['map_z', 'map_b', 'map_c'],
            $this->fetchStoredMapNamesOrderedBy('id'),
        );
    }

    public function testReplacementKeepsTheManualClosureOfTheMapOfTheSameNameAndDropsTheOthers(): void
    {
        $this->storeMapConfigurations([['mapName' => 'kept_map'], ['mapName' => 'removed_map'], ['mapName' => 'renamed_map']]);
        $closedAt = new DateTimeImmutable('2026-12-12 10:00:00');
        $reopensAt = new DateTimeImmutable('2026-12-15 08:00:00');
        $this->closeStoredMapManually('kept_map', $closedAt, $reopensAt);
        $this->closeStoredMapManually('removed_map', $closedAt, null);
        $this->closeStoredMapManually('renamed_map', $closedAt, null);

        $this->importFileContents($this->createImporter(), '[{"mapName": "kept_map"}, {"mapName": "Renamed_Map"}, {"mapName": "new_map"}]');

        $mapManualClosureRepository = static::getContainer()->get(MapManualClosureRepository::class);
        $keptManualClosure = $mapManualClosureRepository->findManualClosureByMapName('kept_map');
        $this->assertNotNull($keptManualClosure);
        $this->assertSame($closedAt->getTimestamp(), $keptManualClosure->startedAt->getTimestamp());
        $this->assertSame($reopensAt->getTimestamp(), $keptManualClosure->reopensAt?->getTimestamp());
        $this->assertSame(['kept_map'], array_keys($mapManualClosureRepository->findManualClosuresKeyedByMapName()));
    }

    public function testMapDroppedByAnImportAndAddedBackByTheNextOneComesBackOpen(): void
    {
        $this->storeMapConfigurations([['mapName' => 'kept_map'], ['mapName' => 'dropped_map']]);
        $this->closeStoredMapManually('dropped_map', new DateTimeImmutable('2026-12-12 10:00:00'), null);

        $this->importFileContents($this->createImporter(), '[{"mapName": "kept_map"}]');
        $this->importFileContents($this->createImporter(), '[{"mapName": "kept_map"}, {"mapName": "dropped_map"}]');

        $this->assertNull(static::getContainer()->get(MapManualClosureRepository::class)->findManualClosureByMapName('dropped_map'));
        $this->assertSame(0, $this->countRows('map_manual_closure'));
    }

    public function testMapImportedUnderTheNameOfALeftoverClosureComesInOpen(): void
    {
        $this->storeMapConfigurations([['mapName' => 'kept_map']]);
        $this->storeLeftoverManualClosure('new_map', '2026-12-12 10:00:00');

        $this->importFileContents($this->createImporter(), '[{"mapName": "kept_map"}, {"mapName": "new_map"}]');

        $this->assertSame(0, $this->countRows('map_manual_closure'));
    }

    public function testReplacementKeepsTheFirstPassOfTheRepeatedOctoberHourOfAClosureEnd(): void
    {
        $this->storeMapConfigurations([['mapName' => 'kept_map']]);
        $reopensAtFirstPass = new DateTimeImmutable('2026-10-25T02:30:00+02:00');
        $this->closeStoredMapManually('kept_map', new DateTimeImmutable('2026-10-20T10:00:00+02:00'), $reopensAtFirstPass);

        $this->importFileContents($this->createImporter(), '[{"mapName": "kept_map"}]');

        $keptManualClosure = static::getContainer()->get(MapManualClosureRepository::class)->findManualClosureByMapName('kept_map');
        $this->assertNotNull($keptManualClosure);
        $this->assertSame($reopensAtFirstPass->getTimestamp(), $keptManualClosure->reopensAt?->getTimestamp());
        $this->assertSame('2026-10-25T02:30:00+02:00', $keptManualClosure->reopensAt?->format('c'));
    }

    public function testClosingAMapDoesNotChangeTheConfigurationFingerprint(): void
    {
        $this->storeMapConfigurations([['mapName' => 'delivery_fleet', 'custom_message' => 'Retour demain']]);
        $openFingerprint = $this->computeStoredConfigurationFingerprint();

        $this->closeStoredMapManually('delivery_fleet', new DateTimeImmutable('2026-12-12 10:00:00'), new DateTimeImmutable('2026-12-15 08:00:00'));

        $this->assertSame($openFingerprint, $this->computeStoredConfigurationFingerprint());

        $this->reopenStoredMap('delivery_fleet');

        $this->assertSame($openFingerprint, $this->computeStoredConfigurationFingerprint());
    }

    public function testPreviewTakenBeforeAClosureStillReplacesTheConfiguration(): void
    {
        $this->storeMapConfigurations([['mapName' => 'delivery_fleet']]);
        $importer = $this->createImporter();
        $importAnalysisResult = $importer->analyseFileContents('[{"mapName": "delivery_fleet", "custom_message": "Retour demain"}]');
        $fingerprintOfThePreview = $importer->buildPreview($importAnalysisResult)->configurationFingerprint;

        $this->closeStoredMapManually('delivery_fleet', new DateTimeImmutable('2026-12-12 10:00:00'), null);
        $importer->replaceConfiguration($importAnalysisResult, $fingerprintOfThePreview);

        $this->assertSame(
            'Retour demain',
            $this->getDatabaseConnection()->fetchOne("SELECT custom_message FROM map_definition WHERE name = 'delivery_fleet'"),
        );
        $this->assertNotNull(static::getContainer()->get(MapManualClosureRepository::class)->findManualClosureByMapName('delivery_fleet'));
    }

    public function testImportedObjectsAreNumberedWithoutRepeatWhenAStoredObjectWasDeleted(): void
    {
        $this->storeMapConfigurations([[
            'mapName' => 'delivery_fleet',
            'objects' => [$this->buildHttpObject('First'), $this->buildHttpObject('Second'), $this->buildHttpObject('Third')],
        ]]);
        $this->getDatabaseConnection()->executeStatement("DELETE FROM geolocated_object_definition WHERE name = 'Second'");

        $this->importFileContents($this->createImporter(), json_encode([[
            'mapName' => 'delivery_fleet',
            'objects' => [$this->buildHttpObject('First'), $this->buildHttpObject('Second'), $this->buildHttpObject('Third'), $this->buildHttpObject('Fourth')],
        ]], JSON_THROW_ON_ERROR));

        $storedPositions = $this->getDatabaseConnection()->fetchFirstColumn('SELECT position FROM geolocated_object_definition ORDER BY position');
        $this->assertSame([0, 1, 2, 3], array_map('intval', $storedPositions));
    }

    public function testFailureWhileStoringRollsTheWholeReplacementBack(): void
    {
        $this->storeMapConfigurations($this->readProjectJsonFile('tests/Fixtures/geoloc_test.json'));
        $rowCountsBeforeImport = $this->countConfigurationRows();
        $importer = $this->createImporter();
        $importAnalysisResult = $importer->analyseFileContents('[{"mapName": "map_replacing_everything"}]');
        static::getContainer()->get(EntityManagerInterface::class)->getEventManager()->addEventListener(
            Events::onFlush,
            new class {
                public function onFlush(): void
                {
                    throw new RuntimeException('Simulated failure while storing the maps.');
                }
            },
        );

        try {
            $importer->replaceConfiguration($importAnalysisResult, $this->computeStoredConfigurationFingerprint());
            $this->fail('The simulated failure did not stop the replacement.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure while storing the maps.', $exception->getMessage());
        }

        $this->assertSame($rowCountsBeforeImport, $this->countConfigurationRows());
    }

    public function testConfigurationChangedSinceTheAnalysisIsNotReplaced(): void
    {
        $this->storeMapConfigurations([['mapName' => 'map_a'], ['mapName' => 'map_b']]);
        $importer = $this->createImporter();
        $importAnalysisResult = $importer->analyseFileContents('[{"mapName": "map_replacing_everything"}]');
        $fingerprintBeforeTheChange = $this->computeStoredConfigurationFingerprint();
        $this->getDatabaseConnection()->executeStatement("UPDATE map_definition SET custom_message = 'Modifié ailleurs' WHERE name = 'map_b'");
        $rowCountsBeforeReplacement = $this->countConfigurationRows();

        try {
            $importer->replaceConfiguration($importAnalysisResult, $fingerprintBeforeTheChange);
            $this->fail('A configuration changed since the analysis was replaced.');
        } catch (StaleConfigurationImportException) {
        }

        $this->assertSame($rowCountsBeforeReplacement, $this->countConfigurationRows());
        $this->assertSame(
            'Modifié ailleurs',
            $this->getDatabaseConnection()->fetchOne("SELECT custom_message FROM map_definition WHERE name = 'map_b'"),
        );
    }

    private function importFileContents(MapConfigurationImporter $importer, string $fileContents): void
    {
        $importAnalysisResult = $importer->analyseFileContents($fileContents);
        $this->assertSame([], $importAnalysisResult->errors);

        $importer->replaceConfiguration($importAnalysisResult, $this->computeStoredConfigurationFingerprint());
        static::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function previewFileContents(MapConfigurationImporter $importer, string $fileContents): MapConfigurationImportPreview
    {
        $importAnalysisResult = $importer->analyseFileContents($fileContents);
        $this->assertSame([], $importAnalysisResult->errors);

        return $importer->buildPreview($importAnalysisResult);
    }

    private function assertDatabaseFilesHoldTheMapNameButNoSecret(string $mapName): void
    {
        $this->getDatabaseConnection()->executeStatement('PRAGMA wal_checkpoint(TRUNCATE)');

        $databaseFilePaths = glob($this->dataDirectory . '/geoloc-map.sqlite*');
        $this->assertIsArray($databaseFilePaths);
        $this->assertNotEmpty($databaseFilePaths);

        $contentOfEveryDatabaseFile = '';
        foreach ($databaseFilePaths as $databaseFilePath) {
            $contentOfEveryDatabaseFile .= file_get_contents($databaseFilePath);
        }

        // assertStringNotContainsString() would print the whole binary file on failure.
        $this->assertTrue(str_contains($contentOfEveryDatabaseFile, $mapName), 'The map name is missing from the database files.');
        $this->assertSame(0, substr_count($contentOfEveryDatabaseFile, self::SECRET_API_KEY), 'The API key is readable in the database files.');
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function createMapConfigBuilder(array $pivotMapConfigurations): MapConfigBuilder
    {
        return MapConfigBuilderFactory::build(new JsonMapConfigurationSource($pivotMapConfigurations));
    }

    private function createImporter(): MapConfigurationImporter
    {
        $container = static::getContainer();

        return new MapConfigurationImporter(
            $container->get(PivotMapConfigurationValidator::class),
            $container->get(MapDefinitionRepository::class),
            $container->get(MapManualClosureRepository::class),
            $this->createStoredMapPivotReader(),
            $container->get(MapDefinitionConverter::class),
            $container->get(EntityManagerInterface::class),
            new MockClock('2026-12-07 10:00:00'),
            new MapConfigurationChangeDescriber(),
        );
    }

    private function createExporter(): MapConfigurationExporter
    {
        return new MapConfigurationExporter(
            $this->createStoredMapPivotReader(),
            new MockClock('2026-12-07 10:00:00'),
            $this->getDatabaseConnection(),
        );
    }

    private function createStoredMapPivotReader(): StoredMapPivotReader
    {
        $container = static::getContainer();

        return new StoredMapPivotReader(
            $container->get(MapDefinitionRepository::class),
            $container->get(GeolocatedObjectDefinitionLoader::class),
            $container->get(MapDefinitionConverter::class),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildHttpObject(string $geolocatedObjectName): array
    {
        return [
            'name' => $geolocatedObjectName,
            'url' => 'https://api.example.com/' . strtolower($geolocatedObjectName),
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ];
    }
}
