<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Service\DatabaseMapConfigurationSource;
use App\Service\FrenchHolidayCalculator;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Service\MapConfigurationSourceInterface;
use App\Service\MapDefinitionConverter;
use App\Service\PivotMapConfigurationValidator;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class DatabaseMapConfigurationSourceTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DatabaseMapConfigurationSource $databaseSource;

    private MapDefinitionConverter $mapDefinitionConverter;

    private HttpClientInterface $httpClient;

    private FrenchHolidayCalculator $holidayCalculator;

    protected function setUp(): void
    {
        $this->httpClient = $this->createStub(HttpClientInterface::class);
        $this->holidayCalculator = new FrenchHolidayCalculator();

        $this->useTemporarySqliteDatabase();
        $this->createDatabaseSchema(self::bootKernel());

        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get('doctrine.dbal.default_connection');
        $this->databaseSource = $container->get(DatabaseMapConfigurationSource::class);
        $this->mapDefinitionConverter = $container->get(MapDefinitionConverter::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testFindByMapNameReturnsTheMatchingMapConfiguration(): void
    {
        $this->persistMapConfigurations([
            ['mapName' => 'first_map', 'default_zoom_level' => 10],
            ['mapName' => 'second_map', 'default_zoom_level' => 14],
        ]);

        $mapConfiguration = $this->databaseSource->findByMapName('second_map');

        $this->assertSame([
            'mapName' => 'second_map',
            'default_latitude' => 0.0,
            'default_longitude' => 0.0,
            'default_zoom_level' => 14,
            'refresh_interval' => 5000,
            'time_ranges' => [],
            'objects' => [],
        ], $mapConfiguration);
    }

    public function testFindByMapNameReturnsNullForAnUnknownMapName(): void
    {
        $this->persistMapConfigurations([['mapName' => 'first_map']]);

        $this->assertNull($this->databaseSource->findByMapName('unknown_map'));
    }

    public function testFindAllReturnsEveryMapConfigurationInInsertionOrder(): void
    {
        $this->persistMapConfigurations([['mapName' => 'zeta_map'], ['mapName' => 'alpha_map']]);

        $this->assertSame(['zeta_map', 'alpha_map'], $this->extractMapNames($this->databaseSource->findAll()));
    }

    public function testFindAllReturnsNothingOnAnEmptyBase(): void
    {
        $this->assertSame([], $this->databaseSource->findAll());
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
    public function testExampleFileIsServedTheSameFromTheDatabaseAndExportsTheSameAfterReimport(string $exampleFileRelativePath): void
    {
        $pivotMapConfigurations = $this->readExampleFile($exampleFileRelativePath);
        $validationResult = (new PivotMapConfigurationValidator())->validate($pivotMapConfigurations);
        $this->assertSame([], $validationResult->errors);
        $this->persistMapConfigurations($validationResult->acceptedMapConfigurations);

        $exportedMapConfigurations = $this->databaseSource->findAll();

        $this->assertSame($this->extractMapNames($pivotMapConfigurations), $this->extractMapNames($exportedMapConfigurations));

        $jsonMapConfigBuilder = $this->createMapConfigBuilder(new JsonMapConfigurationSource($pivotMapConfigurations));
        $databaseMapConfigBuilder = $this->createMapConfigBuilder($this->databaseSource);
        foreach ($this->extractMapNames($pivotMapConfigurations) as $mapName) {
            $this->assertEquals(
                $jsonMapConfigBuilder->buildMapConfig($mapName),
                $databaseMapConfigBuilder->buildMapConfig($mapName),
                sprintf('Map "%s" is not served the same from the database', $mapName),
            );
        }

        $this->deleteEveryMap();
        $this->persistMapConfigurations($exportedMapConfigurations);

        $this->assertSame($exportedMapConfigurations, $this->databaseSource->findAll());
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function persistMapConfigurations(array $pivotMapConfigurations): void
    {
        $createdAt = new DateTimeImmutable('2026-12-06 10:00:00');
        foreach ($pivotMapConfigurations as $pivotMapConfiguration) {
            $this->entityManager->persist($this->mapDefinitionConverter->toMapDefinition($pivotMapConfiguration, $createdAt));
        }
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function deleteEveryMap(): void
    {
        $this->connection->executeStatement('DELETE FROM map_definition');
        $this->assertSame([], $this->databaseSource->findAll());
    }

    private function createMapConfigBuilder(MapConfigurationSourceInterface $mapConfigurationSource): MapConfigBuilder
    {
        return new MapConfigBuilder($mapConfigurationSource, $this->httpClient, $this->holidayCalculator, new NullLogger());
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
    private function readExampleFile(string $exampleFileRelativePath): array
    {
        $exampleFileContent = file_get_contents(dirname(__DIR__, 2) . '/' . $exampleFileRelativePath);
        $this->assertIsString($exampleFileContent);

        return json_decode($exampleFileContent, true, flags: JSON_THROW_ON_ERROR);
    }
}
