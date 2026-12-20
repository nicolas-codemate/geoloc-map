<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Enum\InitialImportStatus;
use App\Exception\InvalidEncryptionKeyException;
use App\Model\ConfigurationBackup;
use App\Repository\MapDefinitionRepository;
use App\Repository\MapManualClosureRepository;
use App\Service\ConfigurationBackupStore;
use App\Service\DatabaseMapConfigurationSource;
use App\Service\GeolocatedObjectDefinitionLoader;
use App\Service\InitialMapConfigurationImporter;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigurationChangeDescriber;
use App\Service\MapConfigurationImporter;
use App\Service\MapDefinitionConverter;
use App\Service\PivotMapConfigurationValidator;
use App\Service\RawMapConfigurationReaderInterface;
use App\Service\StoredMapPivotReader;
use App\Tests\Support\BufferedLogMessagesTrait;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\ErrorHandler\BufferingLogger;

class InitialMapConfigurationImporterTest extends KernelTestCase
{
    use BufferedLogMessagesTrait;
    use TemporarySqliteDatabaseTrait;

    private BufferingLogger $logger;

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testImportsEveryMapIntoAnEmptyBase(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $fixtureMapConfigurations = $this->readTestFixture();
        $this->replaceGeolocObjectsInput($fixtureMapConfigurations);

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::Imported, $importStatus);
        $this->assertSame($this->extractMapNames($fixtureMapConfigurations), $this->extractMapNames($this->findAllStoredMaps()));
        $this->assertContains('Initial import done: 6 maps imported from GEOLOC_OBJECTS', $this->cleanLogMessages(LogLevel::INFO));
    }

    public function testSecondImportLeavesThePopulatedBaseUntouched(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput($this->readTestFixture());
        $importer = $this->createImporter();
        $this->assertSame(InitialImportStatus::Imported, $importer->importWhenDatabaseIsEmpty());

        $this->getDatabaseConnection()->executeStatement(
            'UPDATE map_definition SET custom_message = ? WHERE name = ?',
            ['Message modifié en base', 'test_map_always_open'],
        );
        $this->replaceGeolocObjectsInput([['mapName' => 'map_added_to_geoloc_objects_later']]);

        $this->assertSame(InitialImportStatus::DatabaseAlreadyHoldsMaps, $importer->importWhenDatabaseIsEmpty());

        $storedMaps = $this->findAllStoredMaps();
        $this->assertCount(6, $storedMaps);
        $this->assertSame('Message modifié en base', $storedMaps[0]['custom_message']);
        $this->assertContains(
            'Initial import skipped: the database already holds maps, GEOLOC_OBJECTS is ignored',
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testInvalidDayAndInvalidSlotRefuseTheWholeImport(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput([
            ['mapName' => 'valid_map'],
            ['mapName' => 'map_with_invalid_day', 'time_ranges' => [['days' => ['Mondy'], 'startTime' => '08:00', 'endTime' => '18:00']]],
            ['mapName' => 'map_with_invalid_slot', 'time_ranges' => [['days' => ['Monday'], 'timeSlots' => [['startTime' => '18:00', 'endTime' => '08:00']]]]],
        ]);

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::InvalidConfiguration, $importStatus);
        $this->assertSame([], $this->findAllStoredMaps());
        $this->assertSame([
            'Initial import: configuration error: Carte « map_with_invalid_day » (2e du fichier), time_ranges[0].days[0] : « Mondy » n\'est pas un jour reconnu.',
            'Initial import: configuration error: Carte « map_with_invalid_slot » (3e du fichier), time_ranges[0].timeSlots[0] : Le créneau de 18:00 à 08:00 passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de 18:00 à 23:59 et de 00:00 à 08:00.',
            'Initial import aborted: no map was imported',
        ], $this->cleanLogMessages(LogLevel::ERROR));
    }

    public function testNumberTooLargeForADoubleRefusesTheWholeImportAndTheCommandSucceeds(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput(json_decode(
            '[{"mapName":"map_with_huge_query_parameter","objects":[{"name":"o","enable_sandbox":true,"query_params":{"radius":1e999}}]},'
            . '{"mapName":"map_with_huge_latitude","default_latitude":1e999}]',
            true,
            flags: JSON_THROW_ON_ERROR,
        ));

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::InvalidConfiguration, $importStatus);
        $this->assertSame([
            'Initial import: configuration error: Carte « map_with_huge_query_parameter » (1re du fichier), objects[0].query_params.radius : la valeur contient un nombre trop grand pour être enregistré.',
            'Initial import: configuration error: Carte « map_with_huge_latitude » (2e du fichier), default_latitude : La latitude doit être comprise entre -90 et 90.',
            'Initial import aborted: no map was imported',
        ], $this->cleanLogMessages(LogLevel::ERROR));

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('GEOLOC_OBJECTS holds invalid values, no map was imported', $commandTester->getDisplay());
        $this->assertSame([], $this->findAllStoredMaps());
    }

    public function testDuplicateMapNameRefusesTheWholeImport(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput([
            ['mapName' => 'duplicated_map', 'default_zoom_level' => 10],
            ['mapName' => 'Duplicated_Map', 'default_zoom_level' => 15],
        ]);

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::InvalidConfiguration, $importStatus);
        $this->assertSame([], $this->findAllStoredMaps());
        $this->assertSame([
            'Initial import: configuration error: Carte « Duplicated_Map » (2e du fichier), mapName : le nom « Duplicated_Map » est déjà utilisé par la 1re carte du fichier.',
            'Initial import aborted: no map was imported',
        ], $this->cleanLogMessages(LogLevel::ERROR));
    }

    public function testDefaultValuesAreImportedAndLoggedAsWarnings(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput([
            ['mapName' => 'map_with_defaults', 'time_ranges' => [['days' => ['Monday'], 'start' => '08:00', 'end' => '18:00']]],
        ]);

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::Imported, $importStatus);
        $storedMaps = $this->findAllStoredMaps();
        $this->assertCount(1, $storedMaps);
        $this->assertSame(12, $storedMaps[0]['default_zoom_level']);
        $this->assertSame([['days' => ['Monday'], 'startTime' => '00:00', 'endTime' => '23:59']], $storedMaps[0]['time_ranges']);
        $this->assertContains(
            'Initial import: configuration warning: Carte « map_with_defaults » (1re du fichier), time_ranges[0] : les clés « start » et « end » sont ignorées : utilisez « startTime » et « endTime » (erreur d\'une ancienne version du fichier d\'exemple).',
            $this->cleanLogMessages(LogLevel::WARNING),
        );
    }

    public function testNonObjectEntryRefusesTheWholeImportWithItsIndex(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput([null, ['mapName' => 'valid_map']]);

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::InvalidConfiguration, $importStatus);
        $this->assertSame([], $this->findAllStoredMaps());
        $this->assertSame([
            'Initial import: configuration error: 1re carte du fichier : la carte doit être un objet JSON.',
            'Initial import aborted: no map was imported',
        ], $this->cleanLogMessages(LogLevel::ERROR));
    }

    public function testRootObjectRefusesTheImportAndTheCommandSucceeds(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('{"mapName": "single_map_without_list"}');
        $this->bootKernelWithEmptyDatabase();

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::InvalidConfiguration, $importStatus);
        $this->assertSame([
            'Initial import: configuration error: fichier : La racine du fichier doit être un tableau de cartes.',
            'Initial import aborted: no map was imported',
        ], $this->cleanLogMessages(LogLevel::ERROR));

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('GEOLOC_OBJECTS holds invalid values, no map was imported', $commandTester->getDisplay());
        $this->assertStringNotContainsString('Initial backup', $commandTester->getDisplay());
        $this->assertSame([], $this->findAllStoredMaps());
    }

    public function testMapsStoredOnceTheBaseWasFoundEmptyAreNotDeleted(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput($this->readTestFixture());
        $storeMapFromTheAdministration = function (): void {
            $this->storeMapConfigurations([['mapName' => 'map_stored_from_the_administration']]);
        };

        $importStatus = $this->createImporter($storeMapFromTheAdministration)->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::DatabaseAlreadyHoldsMaps, $importStatus);
        $this->assertSame(
            ['map_stored_from_the_administration'],
            $this->getDatabaseConnection()->fetchFirstColumn('SELECT name FROM map_definition'),
        );
        $this->assertContains(
            'Initial import skipped: maps were stored during the import, GEOLOC_OBJECTS is ignored',
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testEmptyInputImportsNothing(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput([]);

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::NothingToImport, $importStatus);
        $this->assertSame([], $this->findAllStoredMaps());
        $this->assertContains('Initial import skipped: GEOLOC_OBJECTS holds no map to import', $this->cleanLogMessages(LogLevel::INFO));
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function unreadableGeolocObjectsProvider(): iterable
    {
        yield 'missing json file' => ['/nonexistent/geoloc_missing.json', 'Symfony\Component\DependencyInjection\Exception\RuntimeException'];
        yield 'invalid inline json' => ['[{"mapName": ', 'Symfony\Component\DependencyInjection\Exception\RuntimeException < JsonException'];
        yield 'undefined variable' => [null, 'Symfony\Component\DependencyInjection\Exception\EnvNotFoundException'];
    }

    #[DataProvider('unreadableGeolocObjectsProvider')]
    public function testUnreadableInputLeavesTheBaseEmptyAndTheCommandSucceeds(?string $geolocObjectsValueOrNullWhenUndefined, string $expectedDescription): void
    {
        $this->makeGeolocObjectsUnreadable($geolocObjectsValueOrNullWhenUndefined);
        $this->bootKernelWithEmptyDatabase();

        $importStatus = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportStatus::UnreadableConfiguration, $importStatus);
        $errorMessages = $this->cleanLogMessages(LogLevel::ERROR);
        $this->assertSame(['Initial import aborted: GEOLOC_OBJECTS cannot be read: ' . $expectedDescription], $errorMessages);

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('GEOLOC_OBJECTS cannot be read, no map was imported', $commandTester->getDisplay());
        $this->assertSame([], $this->findAllStoredMaps());
    }

    public function testPopulatedBaseIgnoresAnUnreadableInput(): void
    {
        $this->makeGeolocObjectsUnreadable(null);
        $this->bootKernelWithEmptyDatabase();
        $this->storeMapConfigurations([['mapName' => 'map_already_stored']]);

        $this->assertSame(InitialImportStatus::DatabaseAlreadyHoldsMaps, $this->createImporter()->importWhenDatabaseIsEmpty());

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('the database already holds maps, GEOLOC_OBJECTS is ignored', $commandTester->getDisplay());
    }

    public function testCommandImportsTheMapsOfGeolocObjects(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('./tests/Fixtures/geoloc_test.json');
        $this->bootKernelWithEmptyDatabase();

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Initial import done', $commandTester->getDisplay());
        $this->assertCount(6, $this->findAllStoredMaps());
        $backups = $this->getConfigurationBackupStore()->list();
        $this->assertCount(1, $backups);
        $this->assertSame(ConfigurationBackupReason::Initial, $backups[0]->reason);
        $this->assertStringContainsString('-initial-6maps', $backups[0]->id);
        $this->assertStringContainsString(sprintf('Initial backup written: %s.', $backups[0]->id), $commandTester->getDisplay());
    }

    public function testCommandWithoutEncryptionKeyImportsNothingWritesNoBackupAndSucceeds(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('./tests/Fixtures/geoloc_test.json');
        $this->removeEncryptionKeyEnvironmentValue();
        $this->bootKernelWithEmptyDatabase();

        $commandTester = $this->runImportCommand();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString(
            sprintf('Initial import skipped until a start with a usable encryption key: %s', InvalidEncryptionKeyException::missingFromVariableAndFile($this->getEncryptionKeyFilePath())->getMessage()),
            $commandTester->getDisplay(),
        );
        $this->assertSame([], $this->findAllStoredMaps());
        $this->assertSame([], $this->getConfigurationBackupStore()->list());
    }

    public function testCommandRefusesJsonModeAndCreatesNoDatabase(): void
    {
        $this->setTestEnvironmentVariable('GEOLOC_CONFIG_STORAGE', 'json');
        rmdir($this->dataDirectory);
        self::bootKernel();

        $commandTester = $this->runImportCommand();

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString('json mode: the configuration is GEOLOC_OBJECTS itself, there is no database to import into.', preg_replace('/\s+/', ' ', $commandTester->getDisplay()) ?? '');
        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    public function testCommandBacksUpAPopulatedBaseThatHasNoBackupYet(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->storeMapConfigurations([['mapName' => 'map_stored_before_backups_existed']]);

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('the database already holds maps, GEOLOC_OBJECTS is ignored', $commandTester->getDisplay());
        $backups = $this->getConfigurationBackupStore()->list();
        $this->assertCount(1, $backups);
        $this->assertSame(ConfigurationBackupReason::Initial, $backups[0]->reason);
        $this->assertStringContainsString('-initial-1maps', $backups[0]->id);
        $this->assertStringContainsString('map_stored_before_backups_existed', $this->getConfigurationBackupStore()->readDecryptedContents($backups[0]->id));
    }

    public function testCommandWritesNoInitialBackupWhenAPopulatedBaseAlreadyHasOne(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->storeMapConfigurations([['mapName' => 'map_changed_since_the_last_backup']]);
        $configurationBackupStore = $this->getConfigurationBackupStore();
        $existingBackup = $configurationBackupStore->runExclusively(
            static fn (): ConfigurationBackup => $configurationBackupStore->write('[{"mapName":"map_of_the_last_backup"}]', ConfigurationBackupReason::Modification, 1),
        );

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertEquals([$existingBackup], $configurationBackupStore->list());
        $this->assertStringNotContainsString('Initial backup', $commandTester->getDisplay());
    }

    public function testCommandSucceedsAndKeepsTheImportWhenTheInitialBackupFails(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('./tests/Fixtures/geoloc_test.json');
        $this->bootKernelWithEmptyDatabase();
        touch($this->dataDirectory . '/backups');

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertCount(6, $this->findAllStoredMaps());
        $this->assertStringContainsString('Initial import done', $commandTester->getDisplay());
        $this->assertStringContainsString('Initial backup failed: the error is logged.', $commandTester->getDisplay());
    }

    private function bootKernelWithEmptyDatabase(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
    }

    private function makeGeolocObjectsUnreadable(?string $geolocObjectsValueOrNullWhenUndefined): void
    {
        if (null === $geolocObjectsValueOrNullWhenUndefined) {
            $this->removeGeolocObjectsEnvironmentValue();

            return;
        }

        $this->replaceGeolocObjectsEnvironmentValue($geolocObjectsValueOrNullWhenUndefined);
    }

    /**
     * @param (Closure(): void)|null $beforeReadingGeolocObjects runs once the importer has found the base empty
     */
    private function createImporter(?Closure $beforeReadingGeolocObjects = null): InitialMapConfigurationImporter
    {
        $container = static::getContainer();

        return new InitialMapConfigurationImporter(
            $container->get(MapDefinitionRepository::class),
            new MapConfigurationImporter(
                $container->get(PivotMapConfigurationValidator::class),
                $container->get(MapDefinitionRepository::class),
                $container->get(MapManualClosureRepository::class),
                new StoredMapPivotReader(
                    $container->get(MapDefinitionRepository::class),
                    $container->get(GeolocatedObjectDefinitionLoader::class),
                    $container->get(MapDefinitionConverter::class),
                ),
                $container->get(MapDefinitionConverter::class),
                $container->get(EntityManagerInterface::class),
                new MockClock('2026-12-06 10:00:00'),
                    new MapConfigurationChangeDescriber(),
            ),
            $this->logger,
            static function () use ($container, $beforeReadingGeolocObjects): RawMapConfigurationReaderInterface {
                if (null !== $beforeReadingGeolocObjects) {
                    $beforeReadingGeolocObjects();
                }

                return $container->get(JsonMapConfigurationSource::class);
            },
        );
    }

    private function getConfigurationBackupStore(): ConfigurationBackupStore
    {
        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);

        return $configurationBackupStore;
    }

    private function runImportCommand(): CommandTester
    {
        $this->assertNotNull(self::$kernel);
        $commandTester = new CommandTester((new Application(self::$kernel))->find('app:configuration:import-initial'));
        $commandTester->execute([]);

        return $commandTester;
    }

    /**
     * @param array<int|string, mixed> $mapConfigurations
     */
    private function replaceGeolocObjectsInput(array $mapConfigurations): void
    {
        $mutableSource = static::getContainer()->get(JsonMapConfigurationSource::class);
        $this->assertInstanceOf(MutableMapConfigurationSource::class, $mutableSource);
        $mutableSource->replaceMapConfigurations($mapConfigurations);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findAllStoredMaps(): array
    {
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        return static::getContainer()->get(DatabaseMapConfigurationSource::class)->findAll();
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     * @return list<string>
     */
    private function extractMapNames(array $pivotMapConfigurations): array
    {
        return array_map(
            static fn(array $pivotMapConfiguration): string => $pivotMapConfiguration['mapName'],
            $pivotMapConfigurations,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readTestFixture(): array
    {
        $fixtureContent = file_get_contents(dirname(__DIR__) . '/Fixtures/geoloc_test.json');
        $this->assertIsString($fixtureContent);

        return json_decode($fixtureContent, true, flags: JSON_THROW_ON_ERROR);
    }
}
