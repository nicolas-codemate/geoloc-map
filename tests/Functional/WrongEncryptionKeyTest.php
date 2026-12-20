<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\GeolocationSourceStatusStore;
use App\Service\MapConfigBuilder;
use App\Service\MapScheduleStateCalculator;
use App\Service\MapScheduleStateDescriber;
use App\Tests\Support\LivePropsExtractionTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use App\Twig\Components\MapLive;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\ErrorHandler\BufferingLogger;

class WrongEncryptionKeyTest extends WebTestCase
{
    use LivePropsExtractionTrait;
    use TemporarySqliteDatabaseTrait;

    private const string MIXED_FLEET_MAP_NAME = 'mixed_fleet';

    private const string ENCRYPTED_ONLY_MAP_NAME = 'encrypted_only_fleet';

    private const string ENCRYPTED_ONLY_CUSTOM_MESSAGE = 'Véhicule non disponible';

    private const string SANDBOX_OBJECT_NAME = 'Sandbox car';

    private const int REFRESH_COUNT = 3;

    private BufferingLogger $mapLiveLogger;

    protected function setUp(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations([
            [
                'mapName' => self::MIXED_FLEET_MAP_NAME,
                'objects' => [$this->buildEncryptedObject('Van'), ['name' => self::SANDBOX_OBJECT_NAME, 'enable_sandbox' => true]],
            ],
            [
                'mapName' => self::ENCRYPTED_ONLY_MAP_NAME,
                'custom_message' => self::ENCRYPTED_ONLY_CUSTOM_MESSAGE,
                'objects' => [$this->buildEncryptedObject('Truck')],
            ],
        ]);
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function encryptionKeyOtherThanTheStoringOneProvider(): iterable
    {
        yield 'another valid key' => ['dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs'];
    }

    public function testMalformedKeyServesNoMap(): void
    {
        $this->replaceEncryptionKeyEnvironmentValue('short');
        $client = static::createClient();

        foreach ([self::MIXED_FLEET_MAP_NAME, self::ENCRYPTED_ONLY_MAP_NAME] as $mapName) {
            $client->request('GET', '/' . $mapName);

            self::assertResponseStatusCodeSame(404, $mapName);
        }
    }

    #[DataProvider('encryptionKeyOtherThanTheStoringOneProvider')]
    public function testMapPageIsServedWithoutWaitingForTheSourcesWhenAnObjectCannotBeDecrypted(string $encryptionKey): void
    {
        $this->replaceEncryptionKeyEnvironmentValue($encryptionKey);
        $client = static::createClient();
        $client->catchExceptions(false);

        $crawler = $client->request('GET', '/' . self::MIXED_FLEET_MAP_NAME);

        self::assertResponseIsSuccessful();
        $liveProps = $this->extractLiveProps($crawler);
        $this->assertTrue($liveProps['isLoading']);
        $this->assertFalse($liveProps['hasMarkers']);
        $this->assertSame([], $liveProps['map']['markers']);
    }

    #[DataProvider('encryptionKeyOtherThanTheStoringOneProvider')]
    public function testMapPageShowsTheCustomMessageWhenNoObjectCanBeDecrypted(string $encryptionKey): void
    {
        $this->replaceEncryptionKeyEnvironmentValue($encryptionKey);
        $client = static::createClient();
        $client->catchExceptions(false);

        $crawler = $client->request('GET', '/' . self::ENCRYPTED_ONLY_MAP_NAME);

        self::assertResponseIsSuccessful();
        $liveProps = $this->extractLiveProps($crawler);
        $this->assertFalse($liveProps['hasMarkers']);
        $this->assertSame(self::ENCRYPTED_ONLY_CUSTOM_MESSAGE, $liveProps['customMessage']);
        $this->assertSame([], $liveProps['map']['markers']);
    }

    #[DataProvider('encryptionKeyOtherThanTheStoringOneProvider')]
    public function testRefreshKeepsServingTheMapsWhenAnObjectCannotBeDecrypted(string $encryptionKey): void
    {
        $this->replaceEncryptionKeyEnvironmentValue($encryptionKey);
        self::bootKernel();
        $this->mapLiveLogger = new BufferingLogger();
        $mixedFleetMapLive = $this->openMapLive(self::MIXED_FLEET_MAP_NAME);
        $encryptedOnlyMapLive = $this->openMapLive(self::ENCRYPTED_ONLY_MAP_NAME);

        for ($refreshNumber = 1; $refreshNumber <= self::REFRESH_COUNT; ++$refreshNumber) {
            $mixedFleetMapLive->refreshMap();
            $encryptedOnlyMapLive->refreshMap();

            $this->assertSame([self::SANDBOX_OBJECT_NAME], array_column($mixedFleetMapLive->getMap()->toArray()['markers'], 'id'));
            $this->assertTrue($mixedFleetMapLive->hasMarkers);
            $this->assertFalse($encryptedOnlyMapLive->hasMarkers);
            $this->assertSame(self::ENCRYPTED_ONLY_CUSTOM_MESSAGE, $encryptedOnlyMapLive->customMessage);
        }

        $criticalLogs = array_filter($this->mapLiveLogger->cleanLogs(), static fn(array $log): bool => 'critical' === $log[0]);
        $this->assertSame([], $criticalLogs, 'An object that cannot be decrypted must not be fetched.');
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEncryptedObject(string $geolocatedObjectName): array
    {
        return [
            'name' => $geolocatedObjectName,
            'url' => 'https://api.example.com/' . strtolower($geolocatedObjectName),
            'query_params' => ['api_key' => 'secret-api-key-4f9c2b'],
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
        ];
    }

    private function openMapLive(string $mapName): MapLive
    {
        $container = static::getContainer();
        $geolocatedObjectsPool = $container->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);

        $mapLive = new MapLive(
            $container->get(MapConfigBuilder::class),
            $container->get(MapScheduleStateCalculator::class),
            $container->get(MapScheduleStateDescriber::class),
            $this->mapLiveLogger,
            $geolocatedObjectsPool,
            new GeolocationSourceStatusStore($geolocatedObjectsPool, $this->mapLiveLogger, new Clock()),
        );
        $mapLive->mapName = $mapName;
        $mapLive->getMap();
        $mapLive->refreshMap();

        return $mapLive;
    }
}
