<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\MapDefinition;
use App\Repository\MapDefinitionRepository;
use App\Service\ContentEncrypter;
use App\Service\GeolocatedObjectDefinitionLoader;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;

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

    public function testKeyFileWrittenAfterAFailedEncryptionIsUsedBySameKernel(): void
    {
        $this->removeEncryptionKeyEnvironmentValue();
        self::bootKernel();
        $contentEncrypter = $this->getService(ContentEncrypter::class);

        try {
            $contentEncrypter->encrypt('secret-api-key-4f9c2b', 'geoloc-map/test/v1');
            $this->fail('Encrypting without a key must fail.');
        } catch (KeyManagementExceptionInterface $keyManagementException) {
            $this->assertStringStartsWith('GEOLOC_ENCRYPTION_KEY is empty.', $keyManagementException->getMessage());
        }

        $this->writeEncryptionKeyFile(self::KEY_IN_FILE . "\n");
        $encryptedContents = $contentEncrypter->encrypt('secret-api-key-4f9c2b', 'geoloc-map/test/v1');

        $this->assertSame('secret-api-key-4f9c2b', $contentEncrypter->decrypt($encryptedContents, 'geoloc-map/test/v1'));
    }

    public function testKeyFileUnreadableAtDecryptionGivesAnUnreadableObject(): void
    {
        $this->removeEncryptionKeyEnvironmentValue();
        $keyFilePath = $this->writeEncryptionKeyFile(self::KEY_IN_FILE);
        $this->storeMapWithOneGeolocatedObject();

        self::ensureKernelShutdown();
        self::bootKernel();
        $this->removeEncryptionKeyFile();
        mkdir($keyFilePath);

        $mapDefinitionRepository = $this->getService(MapDefinitionRepository::class);
        $mapDefinition = $mapDefinitionRepository->findOneWithTimeRulesByName(self::MAP_NAME);
        $this->assertInstanceOf(MapDefinition::class, $mapDefinition);
        $geolocatedObjectDefinitionLoader = $this->getService(GeolocatedObjectDefinitionLoader::class);

        $geolocatedObjectsLoadResult = $geolocatedObjectDefinitionLoader->loadGeolocatedObjectsOfMap($mapDefinition);

        $this->assertSame([], $geolocatedObjectsLoadResult->readableGeolocatedObjects);
        $this->assertCount(1, $geolocatedObjectsLoadResult->unreadableGeolocatedObjects);
        $this->assertSame('Van', $geolocatedObjectsLoadResult->unreadableGeolocatedObjects[0]->name);
        $this->assertStringStartsWith(
            sprintf('The key file "%s" cannot be read:', $keyFilePath),
            $geolocatedObjectsLoadResult->unreadableGeolocatedObjects[0]->failureReason,
        );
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
        $entityManager = $this->getService(EntityManagerInterface::class);
        $entityManager->clear();

        $mapDefinitionRepository = $this->getService(MapDefinitionRepository::class);
        $mapDefinition = $mapDefinitionRepository->findOneWithTimeRulesByName(self::MAP_NAME);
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
