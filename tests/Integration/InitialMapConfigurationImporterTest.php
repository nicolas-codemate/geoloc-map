<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\InitialImportOutcome;
use App\Repository\MapDefinitionRepository;
use App\Service\DatabaseMapConfigurationSource;
use App\Service\InitialMapConfigurationImporter;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigurationSourceInterface;
use App\Service\MapDefinitionConverter;
use App\Service\PivotMapConfigurationValidator;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\ErrorHandler\BufferingLogger;

class InitialMapConfigurationImporterTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
        $this->useTemporarySqliteDatabase('database');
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

        $importOutcome = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportOutcome::Imported, $importOutcome);
        $this->assertSame($this->extractMapNames($fixtureMapConfigurations), $this->extractMapNames($this->findAllStoredMaps()));
        $this->assertContains('Initial import done: 6 maps imported from GEOLOC_OBJECTS', $this->cleanLogMessages(LogLevel::INFO));
    }

    public function testSecondImportLeavesThePopulatedBaseUntouched(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput($this->readTestFixture());
        $importer = $this->createImporter();
        $this->assertSame(InitialImportOutcome::Imported, $importer->importWhenDatabaseIsEmpty());

        $this->getConnection()->executeStatement(
            'UPDATE map_definition SET custom_message = ? WHERE name = ?',
            ['Message modifié en base', 'test_map_always_open'],
        );
        $this->replaceGeolocObjectsInput([['mapName' => 'map_added_to_geoloc_objects_later']]);

        $this->assertSame(InitialImportOutcome::DatabaseAlreadyHoldsMaps, $importer->importWhenDatabaseIsEmpty());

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

        $importOutcome = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportOutcome::InvalidConfiguration, $importOutcome);
        $this->assertSame([], $this->findAllStoredMaps());
        $errorMessages = $this->cleanLogMessages(LogLevel::ERROR);
        $this->assertCount(3, $errorMessages);
        $this->assertStringContainsString('Map "map_with_invalid_day", time range 0: Invalid day format', $errorMessages[0]);
        $this->assertStringContainsString('Map "map_with_invalid_slot", time range 0:', $errorMessages[1]);
        $this->assertSame('Initial import aborted: no map was imported', $errorMessages[2]);
    }

    public function testNumberTooLargeForADoubleRefusesTheWholeImportAndTheCommandSucceeds(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput(json_decode(
            '[{"mapName":"map_with_huge_query_parameter","objects":[{"name":"o","query_params":{"radius":1e999}}]},'
            . '{"mapName":"map_with_huge_latitude","default_latitude":1e999}]',
            true,
            flags: JSON_THROW_ON_ERROR,
        ));

        $importOutcome = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportOutcome::InvalidConfiguration, $importOutcome);
        $this->assertSame([
            'Initial import: Map "map_with_huge_query_parameter", object 0: "query_params" must hold finite numbers only',
            'Initial import: Map "map_with_huge_latitude": "default_latitude" must be a finite number',
            'Initial import aborted: no map was imported',
        ], $this->cleanLogMessages(LogLevel::ERROR));

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('GEOLOC_OBJECTS holds invalid values, no map was imported', $commandTester->getDisplay());
        $this->assertSame([], $this->findAllStoredMaps());
    }

    public function testDuplicateMapNameKeepsTheFirstMapAndLogsAWarning(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput([
            ['mapName' => 'duplicated_map', 'default_zoom_level' => 10],
            ['mapName' => 'duplicated_map', 'default_zoom_level' => 15],
        ]);

        $importOutcome = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportOutcome::Imported, $importOutcome);
        $storedMaps = $this->findAllStoredMaps();
        $this->assertCount(1, $storedMaps);
        $this->assertSame(10, $storedMaps[0]['default_zoom_level']);
        $this->assertSame(
            ['Initial import: Map at index 1: "mapName" "duplicated_map" is already used by an earlier map, skipped'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
    }

    public function testEmptyInputImportsNothing(): void
    {
        $this->bootKernelWithEmptyDatabase();
        $this->replaceGeolocObjectsInput([]);

        $importOutcome = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportOutcome::NothingToImport, $importOutcome);
        $this->assertSame([], $this->findAllStoredMaps());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unreadableGeolocObjectsProvider(): iterable
    {
        yield 'missing json file' => ['/nonexistent/geoloc_missing.json'];
        yield 'invalid inline json' => ['[{"mapName": '];
        yield 'undefined variable' => [null];
    }

    #[DataProvider('unreadableGeolocObjectsProvider')]
    public function testUnreadableInputLeavesTheBaseEmptyAndTheCommandSucceeds(?string $geolocObjectsValueOrNullWhenUndefined): void
    {
        $this->makeGeolocObjectsUnreadable($geolocObjectsValueOrNullWhenUndefined);
        $this->bootKernelWithEmptyDatabase();

        $importOutcome = $this->createImporter()->importWhenDatabaseIsEmpty();

        $this->assertSame(InitialImportOutcome::UnreadableConfiguration, $importOutcome);
        $errorMessages = $this->cleanLogMessages(LogLevel::ERROR);
        $this->assertCount(1, $errorMessages);
        $this->assertStringStartsWith('Initial import aborted: GEOLOC_OBJECTS cannot be read: ', $errorMessages[0]);

        $commandTester = $this->runImportCommand();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('GEOLOC_OBJECTS cannot be read, no map was imported', $commandTester->getDisplay());
        $this->assertSame([], $this->findAllStoredMaps());
    }

    public function testPopulatedBaseIgnoresAnUnreadableInput(): void
    {
        $this->makeGeolocObjectsUnreadable(null);
        $this->bootKernelWithEmptyDatabase();
        $this->storeMap(['mapName' => 'map_already_stored']);

        $this->assertSame(InitialImportOutcome::DatabaseAlreadyHoldsMaps, $this->createImporter()->importWhenDatabaseIsEmpty());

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

    private function createImporter(): InitialMapConfigurationImporter
    {
        $container = static::getContainer();

        return new InitialMapConfigurationImporter(
            $container->get(MapDefinitionRepository::class),
            $container->get(MapDefinitionConverter::class),
            new PivotMapConfigurationValidator(),
            $container->get(EntityManagerInterface::class),
            new MockClock('2026-12-06 10:00:00'),
            $this->logger,
            static fn(): MapConfigurationSourceInterface => $container->get(JsonMapConfigurationSource::class),
        );
    }

    private function runImportCommand(): CommandTester
    {
        $this->assertNotNull(self::$kernel);
        $commandTester = new CommandTester((new Application(self::$kernel))->find('app:configuration:import-initial'));
        $commandTester->execute([]);

        return $commandTester;
    }

    /**
     * @param list<array<string, mixed>> $mapConfigurations
     */
    private function replaceGeolocObjectsInput(array $mapConfigurations): void
    {
        $mutableSource = static::getContainer()->get(JsonMapConfigurationSource::class);
        $this->assertInstanceOf(MutableMapConfigurationSource::class, $mutableSource);
        $mutableSource->replaceMapConfigurations($mapConfigurations);
    }

    /**
     * @param array<string, mixed> $pivotMapConfiguration
     */
    private function storeMap(array $pivotMapConfiguration): void
    {
        $container = static::getContainer();
        $mapDefinition = $container->get(MapDefinitionConverter::class)->toMapDefinition(
            $pivotMapConfiguration,
            new DateTimeImmutable('2026-12-06 10:00:00'),
        );
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($mapDefinition);
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findAllStoredMaps(): array
    {
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        return static::getContainer()->get(DatabaseMapConfigurationSource::class)->findAll();
    }

    private function getConnection(): Connection
    {
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);

        return $connection;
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
