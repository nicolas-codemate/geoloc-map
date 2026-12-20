<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\MapDefinition;
use App\Repository\MapDefinitionRepository;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;

class GeolocEncryptionKeyFileTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string MAP_NAME = 'delivery_van';

    private const array QUERY_PARAMETERS_WITH_SECRET = ['api_key' => 'secret-api-key-4f9c2b'];

    private const string KEY_IN_FILE = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase('database');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testMapStoredWithTheKeyFileReadsBackWithTheVariableRemoved(): void
    {
        $testSuiteEncryptionKey = $this->readTestSuiteEncryptionKey();
        $this->removeEncryptionKeyEnvironmentValue();
        $this->writeEncryptionKeyFile(self::KEY_IN_FILE . "\n");
        $this->storeMapWithOneGeolocatedObject();

        self::ensureKernelShutdown();
        self::bootKernel();
        $this->assertSame(self::QUERY_PARAMETERS_WITH_SECRET, $this->readStoredQueryParameters());

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue($testSuiteEncryptionKey);
        self::bootKernel();
        $this->expectException(DecryptionFailedException::class);
        $this->readStoredQueryParameters();
    }

    public function testNonBlankVariableWinsOverAKeyFileHoldingAnotherKey(): void
    {
        $this->writeEncryptionKeyFile(self::KEY_IN_FILE);
        $this->storeMapWithOneGeolocatedObject();

        self::ensureKernelShutdown();
        self::bootKernel();
        $this->assertSame(self::QUERY_PARAMETERS_WITH_SECRET, $this->readStoredQueryParameters());

        self::ensureKernelShutdown();
        $this->removeEncryptionKeyEnvironmentValue();
        self::bootKernel();
        $this->expectException(DecryptionFailedException::class);
        $this->readStoredQueryParameters();
    }

    private function storeMapWithOneGeolocatedObject(): void
    {
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([[
            'mapName' => self::MAP_NAME,
            'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => self::QUERY_PARAMETERS_WITH_SECRET]],
        ]]);
    }

    /**
     * @return array<mixed>|null
     */
    private function readStoredQueryParameters(): ?array
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();

        $mapDefinitionRepository = static::getContainer()->get(MapDefinitionRepository::class);
        $this->assertInstanceOf(MapDefinitionRepository::class, $mapDefinitionRepository);
        $mapDefinition = $mapDefinitionRepository->findOneWithTimeRulesAndGeolocatedObjectsByName(self::MAP_NAME);
        $this->assertInstanceOf(MapDefinition::class, $mapDefinition);

        $geolocatedObjects = $mapDefinition->getGeolocatedObjects()->getValues();
        $this->assertCount(1, $geolocatedObjects);

        return $geolocatedObjects[0]->getQueryParameters();
    }

    private function readTestSuiteEncryptionKey(): string
    {
        $testSuiteEncryptionKey = $_SERVER['GEOLOC_ENCRYPTION_KEY'] ?? null;
        $this->assertIsString($testSuiteEncryptionKey);

        return $testSuiteEncryptionKey;
    }
}
