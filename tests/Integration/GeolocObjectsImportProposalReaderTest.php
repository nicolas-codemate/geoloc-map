<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\DependencyInjection\SmartJsonEnvVarProcessor;
use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Enum\ConfigurationReplacementStatus;
use App\Enum\GeolocObjectsImportProposalStatus;
use App\Model\PivotMessages;
use App\Repository\MapDefinitionRepository;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfigurationReplacer;
use App\Service\DatabaseMapConfigurationSource;
use App\Service\GeolocObjectsImportProposalReader;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigurationImporter;
use App\Tests\Support\BufferedLogMessagesTrait;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Tests\Support\MapConfigDescriber;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

class GeolocObjectsImportProposalReaderTest extends KernelTestCase
{
    use BufferedLogMessagesTrait;
    use TemporarySqliteDatabaseTrait;

    private const string DEVIATION_FIXTURE_PATH = './tests/Fixtures/geoloc_objects_with_deviations.json';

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

    public function testDeviationFixtureIsImportableWithOneWarningPerDeviation(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->bootKernelWithEmptyDatabase();

        $proposal = $this->createReader()->read();

        $this->assertSame(GeolocObjectsImportProposalStatus::Importable, $proposal->status);
        $this->assertSame($this->computeStoredConfigurationFingerprint(), $proposal->configurationFingerprint);
        $this->assertSame(hash('sha256', serialize($this->readDeviationFixture())), $proposal->contentFingerprint);
        $analysisResult = $proposal->getAnalysisResult();
        $this->assertSame([], $analysisResult->errors);
        $this->assertSame(['delivery_fleet', 'my car', 'Admin'], array_column($analysisResult->normalizedMapConfigurations, 'mapName'));
        $this->assertSame(self::expectedDeviationFixtureWarnings(), $analysisResult->warnings);
        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testBaseHoldingMapsIgnoresGeolocObjectsEvenUnreadable(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('/nonexistent/geoloc_missing.json');
        $this->bootKernelWithEmptyDatabase();
        $this->storeMapConfigurations([['mapName' => 'map_already_stored']]);

        $proposal = $this->createReader()->read();

        $this->assertSame(GeolocObjectsImportProposalStatus::BaseHoldsMaps, $proposal->status);
        $this->assertNull($proposal->analysisResult);
        $this->assertNull($proposal->contentFingerprint);
        $this->assertNull($proposal->configurationFingerprint);
        $this->assertSame([], $this->logger->cleanLogs());
        $this->expectException(LogicException::class);
        $proposal->getConfigurationFingerprint();
    }

    public function testMapStoredWhileTheConfigurationFingerprintIsTakenMakesTheBaseHoldMaps(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->bootKernelWithEmptyDatabase();
        $managerRegistry = static::getContainer()->get('doctrine');
        $this->assertInstanceOf(ManagerRegistry::class, $managerRegistry);
        $storeMapWhileTheFingerprintIsTaken = fn () => $this->storeMapConfigurations([['mapName' => 'map_stored_meanwhile']]);
        $mapDefinitionRepository = new class ($managerRegistry, $storeMapWhileTheFingerprintIsTaken) extends MapDefinitionRepository {
            /**
             * @param Closure(): void $storeMapWhileTheFingerprintIsTaken
             */
            public function __construct(ManagerRegistry $managerRegistry, private readonly Closure $storeMapWhileTheFingerprintIsTaken)
            {
                parent::__construct($managerRegistry);
            }

            public function computeConfigurationFingerprint(): string
            {
                ($this->storeMapWhileTheFingerprintIsTaken)();

                return parent::computeConfigurationFingerprint();
            }
        };

        $proposal = $this->createReader($mapDefinitionRepository)->read();

        $this->assertSame(GeolocObjectsImportProposalStatus::BaseHoldsMaps, $proposal->status);
        $this->assertSame(['map_stored_meanwhile'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function strictImportProvider(): iterable
    {
        yield 'deviations the strict import refuses' => [self::DEVIATION_FIXTURE_PATH, false];
        yield 'map without deviation' => ['[{"mapName": "fleet", "objects": [{"name": "Van", "enable_sandbox": true}]}]', true];
        yield 'warning the strict import also gives' => ['[{"mapName": "fleet", "comment": "north depot", "objects": [{"name": "Van", "enable_sandbox": true}]}]', true];
        yield 'empty value' => ['', false];
    }

    #[DataProvider('strictImportProvider')]
    public function testStrictImportAcceptanceIsTheAnswerOfTheStrictAnalysis(string $geolocObjectsValue, bool $expectedAcceptance): void
    {
        $this->replaceGeolocObjectsEnvironmentValue($geolocObjectsValue);
        $this->bootKernelWithEmptyDatabase();

        $this->assertSame($expectedAcceptance, $this->createReader()->isAcceptedByStrictImport());
        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testUnreadableGeolocObjectsIsNotAcceptedByTheStrictImportAndIsLogged(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('[{"mapName": ');
        $this->bootKernelWithEmptyDatabase();

        $this->assertFalse($this->createReader()->isAcceptedByStrictImport());
        $this->assertSame(
            ['GEOLOC_OBJECTS cannot be read: Symfony\Component\DependencyInjection\Exception\RuntimeException < JsonException'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function nothingToImportProvider(): iterable
    {
        yield 'undefined variable' => [null];
        yield 'empty value' => [''];
        yield 'blank value' => ['  '];
        yield 'empty list' => ['[]'];
        yield 'empty object' => ['{}'];
    }

    #[DataProvider('nothingToImportProvider')]
    public function testNoMapInGeolocObjectsIsNothingToImportWithoutError(?string $geolocObjectsValueOrNullWhenUndefined): void
    {
        $this->defineGeolocObjects($geolocObjectsValueOrNullWhenUndefined);
        $this->bootKernelWithEmptyDatabase();

        $proposal = $this->createReader()->read();

        $this->assertSame(GeolocObjectsImportProposalStatus::NothingToImport, $proposal->status);
        $this->assertNull($proposal->analysisResult);
        $this->assertNull($proposal->contentFingerprint);
        $this->assertSame([], $this->logger->cleanLogs());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableGeolocObjectsProvider(): iterable
    {
        yield 'missing json file' => ['/nonexistent/geoloc_missing.json', 'Symfony\Component\DependencyInjection\Exception\RuntimeException'];
        yield 'invalid inline json' => ['[{"mapName": ', 'Symfony\Component\DependencyInjection\Exception\RuntimeException < JsonException'];
        yield 'inline json that is not a list' => ['"fleet"', 'Symfony\Component\DependencyInjection\Exception\RuntimeException'];
    }

    #[DataProvider('unreadableGeolocObjectsProvider')]
    public function testUnreadableGeolocObjectsIsLoggedWithoutItsMessage(string $geolocObjectsValue, string $expectedDescription): void
    {
        $this->replaceGeolocObjectsEnvironmentValue($geolocObjectsValue);
        $this->bootKernelWithEmptyDatabase();

        $proposal = $this->createReader()->read();

        $this->assertSame(GeolocObjectsImportProposalStatus::Unreadable, $proposal->status);
        $this->assertNull($proposal->analysisResult);
        $this->assertNull($proposal->contentFingerprint);
        $this->assertSame(['GEOLOC_OBJECTS cannot be read: ' . $expectedDescription], $this->cleanLogMessages(LogLevel::ERROR));
    }

    public function testGeolocObjectsWhoseEveryMapIsDroppedHasNoImportableMap(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue('["x", {"mapName": "admin"}]');
        $this->bootKernelWithEmptyDatabase();

        $proposal = $this->createReader()->read();

        $this->assertSame(GeolocObjectsImportProposalStatus::NoImportableMap, $proposal->status);
        $this->assertNull($proposal->contentFingerprint);
        $analysisResult = $proposal->getAnalysisResult();
        $this->assertSame(
            ['fichier : Aucune carte du fichier ne peut être importée : chacune est ignorée, pour la raison donnée par son avertissement.'],
            $analysisResult->errors,
        );
        $this->assertCount(2, $analysisResult->warnings);
    }

    public function testNumberTooLargeForADoubleDropsItsObjectWithoutAnException(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(
            '[{"mapName": "fleet", "objects": [{"name": "Car", "enable_sandbox": true, "query_params": {"radius": 1e999}}, {"name": "Van", "enable_sandbox": true}]}]',
        );
        $this->bootKernelWithEmptyDatabase();

        $proposal = $this->createReader()->read();

        $this->assertSame(GeolocObjectsImportProposalStatus::Importable, $proposal->status);
        $this->assertNotNull($proposal->contentFingerprint);
        $analysisResult = $proposal->getAnalysisResult();
        $this->assertSame(['Van'], array_column($analysisResult->normalizedMapConfigurations[0]['objects'], 'name'));
        $this->assertSame(
            ["Carte « fleet » (1re du fichier), objects[0].query_params.radius : la valeur contient un nombre trop grand pour être enregistré. L'objet est ignoré."],
            $analysisResult->warnings,
        );
    }

    public function testFileRewrittenBetweenTwoReadsIsReadAgain(): void
    {
        $geolocObjectsFilePath = $this->dataDirectory . '/geoloc.json';
        file_put_contents($geolocObjectsFilePath, '[{"mapName": "first_version"}]');
        $this->replaceGeolocObjectsEnvironmentValue($geolocObjectsFilePath);
        $this->bootKernelWithEmptyDatabase();
        $reader = $this->createReader();
        $firstProposal = $reader->read();

        file_put_contents($geolocObjectsFilePath, '[{"mapName": "corrected_version"}]');
        $secondProposal = $reader->read();

        $this->assertSame(['first_version'], array_column($firstProposal->getAnalysisResult()->normalizedMapConfigurations, 'mapName'));
        $this->assertSame(['corrected_version'], array_column($secondProposal->getAnalysisResult()->normalizedMapConfigurations, 'mapName'));
        $this->assertNotSame($firstProposal->contentFingerprint, $secondProposal->contentFingerprint);
    }

    public function testValueOfTheProcessEnvironmentOnlyIsRead(): void
    {
        $this->removeGeolocObjectsEnvironmentValue();
        putenv('GEOLOC_OBJECTS=[{"mapName": "from_the_process_environment"}]');
        $this->bootKernelWithEmptyDatabase();

        $proposal = $this->createReader()->read();

        $this->assertSame(GeolocObjectsImportProposalStatus::Importable, $proposal->status);
        $this->assertSame(['from_the_process_environment'], array_column($proposal->getAnalysisResult()->normalizedMapConfigurations, 'mapName'));
    }

    public function testImportOfTheDeviationFixtureWritesOnlyTheInitialBackup(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->bootKernelWithEmptyDatabase();
        $proposal = $this->createReader()->read();

        $replacementResult = $this->getConfigurationReplacer()->importGeolocObjects($proposal->getAnalysisResult(), $proposal->getConfigurationFingerprint());

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $replacementResult->status);
        $this->assertSame(ConfigurationBackupRecordingStatus::EmptyConfiguration, $replacementResult->getBeforeReplacementRecordingResult()->status);
        $this->assertSame(['delivery_fleet', 'my car', 'Admin'], $this->fetchStoredMapNamesOrderedBy('id'));
        $backups = $this->getConfigurationBackupStore()->list();
        $this->assertCount(1, $backups);
        $this->assertSame(ConfigurationBackupReason::Initial, $backups[0]->reason);
        $this->assertStringEndsWith('-initial-3maps', $backups[0]->id);
        $this->assertEquals($backups[0], $replacementResult->getAfterReplacementRecordingResult()->backup);
    }

    public function testInitialBackupOfTheDeviationFixtureIsRestoredWithTheKeptValuesAsWarnings(): void
    {
        $initialBackupContents = $this->importTheDeviationFixtureThenReplaceItWithAnotherMap();

        $restoreResult = $this->getConfigurationReplacer()->restore($initialBackupContents);

        $this->assertSame(ConfigurationReplacementStatus::Replaced, $restoreResult->status);
        $this->assertSame(['delivery_fleet', 'my car', 'Admin'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame('1500', (string) $this->fetchStoredRefreshIntervalOfMap('delivery_fleet'));
        $this->assertSame(
            [
                "Carte « delivery_fleet » (1re du fichier), refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 1500 ms) " . PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE,
                "Carte « delivery_fleet » (1re du fichier), last_known_position_max_age : La durée d'affichage de la dernière position connue doit être un nombre entier de minutes. (valeur lue : 90 s) " . PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE,
                'Carte « delivery_fleet » (1re du fichier), objects[0].url : Saisissez une adresse absolue commençant par http:// ou https://. ' . PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE,
                '2e carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ». ' . sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, 'my car'),
                '3e carte du fichier, mapName : Ce nom est réservé : choisissez-en un autre. ' . sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, 'Admin'),
            ],
            $restoreResult->analysisResult->warnings,
        );
    }

    public function testInitialBackupOfTheDeviationFixtureIsStillRefusedByTheStrictImport(): void
    {
        $initialBackupContents = $this->importTheDeviationFixtureThenReplaceItWithAnotherMap();

        $importResult = $this->getConfigurationReplacer()->import($initialBackupContents, $this->computeStoredConfigurationFingerprint());

        $this->assertSame(ConfigurationReplacementStatus::RefusedByValidation, $importResult->status);
        $this->assertSame(['other_map'], $this->fetchStoredMapNamesOrderedBy('id'));
    }

    public function testMapStoredAfterTheProposalWasReadLeavesTheBaseUntouched(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->bootKernelWithEmptyDatabase();
        $proposal = $this->createReader()->read();
        $this->storeMapConfigurations([['mapName' => 'map_stored_from_the_administration']]);

        $replacementResult = $this->getConfigurationReplacer()->importGeolocObjects($proposal->getAnalysisResult(), $proposal->getConfigurationFingerprint());

        $this->assertSame(ConfigurationReplacementStatus::ConfigurationChanged, $replacementResult->status);
        $this->assertSame(['map_stored_from_the_administration'], $this->fetchStoredMapNamesOrderedBy('id'));
        $this->assertSame([], $this->getConfigurationBackupStore()->list());
    }

    public function testImportedMapsAreServedTheSameAsJsonModeServedThem(): void
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->bootKernelWithEmptyDatabase();
        $proposal = $this->createReader()->read();
        $replacementResult = $this->getConfigurationReplacer()->importGeolocObjects($proposal->getAnalysisResult(), $proposal->getConfigurationFingerprint());
        $this->assertSame(ConfigurationReplacementStatus::Replaced, $replacementResult->status);
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();
        $databaseMapConfigurationSource = static::getContainer()->get(DatabaseMapConfigurationSource::class);
        $this->assertInstanceOf(DatabaseMapConfigurationSource::class, $databaseMapConfigurationSource);

        $jsonMapConfigBuilder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource($this->readDeviationFixture()));
        $databaseMapConfigBuilder = MapConfigBuilderFactory::build($databaseMapConfigurationSource);

        // Delivery_Fleet is served by json mode too, but only its first case variant is imported.
        foreach (['delivery_fleet', 'my car', 'Admin'] as $mapName) {
            $this->assertEquals(
                MapConfigDescriber::describeMapConfigWithoutSourceStatusKeys($jsonMapConfigBuilder->buildMapConfig($mapName)),
                MapConfigDescriber::describeMapConfigWithoutSourceStatusKeys($databaseMapConfigBuilder->buildMapConfig($mapName)),
                sprintf('Map "%s" is not served the same from the database', $mapName),
            );
        }
    }

    /**
     * @return list<string>
     */
    private static function expectedDeviationFixtureWarnings(): array
    {
        return [
            "Carte « delivery_fleet » (1re du fichier), refresh_interval : L'intervalle de rafraîchissement doit être un nombre entier de secondes. (valeur lue : 1500 ms) " . PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
            "Carte « delivery_fleet » (1re du fichier), last_known_position_max_age : La durée d'affichage de la dernière position connue doit être un nombre entier de minutes. (valeur lue : 90 s) " . PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
            "Carte « delivery_fleet » (1re du fichier), time_ranges[0].days[0] : « Mondy » n'est pas un jour reconnu. Le jour est ignoré.",
            "Carte « delivery_fleet » (1re du fichier), time_ranges[0] : L'heure « 24:00 » doit être au format HH:MM, de 00:00 à 23:59. Le créneau appliqué est de 08:00 à 23:59 : écrivez ces heures au format HH:MM pour le garder.",
            "Carte « delivery_fleet » (1re du fichier), time_ranges[1] : L'heure « Open » doit être au format HH:MM, de 00:00 à 23:59. La règle est appliquée comme une règle « closed ». Corrigez la règle : écrivez « open » en minuscules.",
            'Carte « delivery_fleet » (1re du fichier), objects[0].url : Saisissez une adresse absolue commençant par http:// ou https://. ' . PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
            '2e carte du fichier : la carte doit être un objet JSON. La carte est ignorée : le mode json ne la sert à aucune adresse.',
            "Carte « delivery_fleet » (3e du fichier), mapName : le nom « delivery_fleet » est déjà utilisé par la 1re carte du fichier. La carte est ignorée : le mode json ne sert que la première carte de ce nom. Donnez-lui un autre nom pour l'importer.",
            "Carte « Delivery_Fleet » (4e du fichier), mapName : le nom « Delivery_Fleet » ne diffère que par les majuscules de « delivery_fleet », le nom de la 1re carte du fichier. Le mode json sert les deux cartes, mais l'administration ne distingue pas les majuscules dans les noms : la carte est ignorée. Créez-la de nouveau dans l'administration sous un autre nom.",
            "5e carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ». Le nom « my car » est importé tel que le mode json le servait, avec la même adresse publique : renommer la carte dans l'administration change cette adresse.",
            "5e carte du fichier, time_ranges[0] : L'heure « 18h00 » doit être au format HH:MM, de 00:00 à 23:59. Le créneau appliqué est de 19:00 à 20:00 : écrivez ces heures au format HH:MM pour le garder.",
            "6e carte du fichier, mapName : Ce nom est réservé : choisissez-en un autre. Le nom « Admin » est importé tel que le mode json le servait, avec la même adresse publique : renommer la carte dans l'administration change cette adresse.",
            '6e carte du fichier, time_ranges : les règles horaires doivent être une liste. Les règles horaires sont ignorées.',
            "6e carte du fichier, time_ranges : Aucune règle horaire n'est gardée : la carte est toujours ouverte, comme en mode json. Corrigez ses règles dans le fichier, ou ajoutez-les ensuite dans l'administration.",
            '7e carte du fichier, mapName : Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ». La carte est ignorée : le mode json ne la sert à aucune adresse.',
        ];
    }

    private function importTheDeviationFixtureThenReplaceItWithAnotherMap(): string
    {
        $this->replaceGeolocObjectsEnvironmentValue(self::DEVIATION_FIXTURE_PATH);
        $this->bootKernelWithEmptyDatabase();
        $proposal = $this->createReader()->read();
        $this->getConfigurationReplacer()->importGeolocObjects($proposal->getAnalysisResult(), $proposal->getConfigurationFingerprint());
        $initialBackups = $this->getConfigurationBackupStore()->list();
        $this->assertCount(1, $initialBackups);
        $initialBackupContents = $this->getConfigurationBackupStore()->readDecryptedContents($initialBackups[0]->id);

        $replacementResult = $this->getConfigurationReplacer()->import('[{"mapName": "other_map"}]', $this->computeStoredConfigurationFingerprint());
        $this->assertSame(ConfigurationReplacementStatus::Replaced, $replacementResult->status);
        $this->assertSame(['other_map'], $this->fetchStoredMapNamesOrderedBy('id'));

        return $initialBackupContents;
    }

    private function fetchStoredRefreshIntervalOfMap(string $mapName): mixed
    {
        return $this->getDatabaseConnection()->fetchOne('SELECT refresh_interval FROM map_definition WHERE name = ?', [$mapName]);
    }

    private function bootKernelWithEmptyDatabase(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
    }

    private function defineGeolocObjects(?string $geolocObjectsValueOrNullWhenUndefined): void
    {
        if (null === $geolocObjectsValueOrNullWhenUndefined) {
            $this->removeGeolocObjectsEnvironmentValue();

            return;
        }

        $this->replaceGeolocObjectsEnvironmentValue($geolocObjectsValueOrNullWhenUndefined);
    }

    private function createReader(?MapDefinitionRepository $mapDefinitionRepository = null): GeolocObjectsImportProposalReader
    {
        $container = static::getContainer();
        $projectDirectory = $container->getParameter('kernel.project_dir');
        $this->assertIsString($projectDirectory);
        $mapDefinitionRepository ??= $container->get(MapDefinitionRepository::class);
        $this->assertInstanceOf(MapDefinitionRepository::class, $mapDefinitionRepository);
        $mapConfigurationImporter = $container->get(MapConfigurationImporter::class);
        $this->assertInstanceOf(MapConfigurationImporter::class, $mapConfigurationImporter);

        return new GeolocObjectsImportProposalReader(
            $mapDefinitionRepository,
            $mapConfigurationImporter,
            new SmartJsonEnvVarProcessor($projectDirectory),
            $this->logger,
        );
    }

    private function getConfigurationReplacer(): ConfigurationReplacer
    {
        $configurationReplacer = static::getContainer()->get(ConfigurationReplacer::class);
        $this->assertInstanceOf(ConfigurationReplacer::class, $configurationReplacer);

        return $configurationReplacer;
    }

    private function getConfigurationBackupStore(): ConfigurationBackupStore
    {
        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);

        return $configurationBackupStore;
    }

    /**
     * @return list<mixed>
     */
    private function readDeviationFixture(): array
    {
        return $this->readProjectJsonFile(self::DEVIATION_FIXTURE_PATH);
    }
}
