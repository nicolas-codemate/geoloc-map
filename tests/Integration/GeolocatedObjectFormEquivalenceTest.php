<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\GeolocatableObject;
use App\Model\GeolocatableObjectInterface;
use App\Service\DatabaseMapConfigurationSource;
use App\Service\FrenchHolidayCalculator;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Service\PivotMapConfigurationValidator;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Validation;

class GeolocatedObjectFormEquivalenceTest extends WebTestCase
{
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string MAP_NAME = 'fleet';

    private const array DOCUMENTED_OBJECT = [
        'name' => 'My Vehicle',
        'url' => 'https://your-gps-api.example.com/location',
        'query_params' => [
            'device_id' => 'your_device_id',
            'api_key' => 'your_api_key',
        ],
        'latitude_json_path' => 'data.latitude',
        'longitude_json_path' => 'data.longitude',
    ];

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testObjectEnteredInTheFormIsStoredAndBuiltLikeTheEquivalentJson(): void
    {
        $client = $this->createLoggedInAdministrationClientWithAnEmptyMap();
        $this->submitDocumentedObjectThroughTheForm($client);
        self::assertResponseStatusCodeSame(303);

        $storedPivotMap = static::getContainer()->get(DatabaseMapConfigurationSource::class)->findByMapName(self::MAP_NAME);
        $this->assertIsArray($storedPivotMap);
        $this->assertSame([[...self::DOCUMENTED_OBJECT, 'enable_sandbox' => false]], $storedPivotMap['objects']);

        $httpClient = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"data": {"latitude": 48.85, "longitude": 2.35}}'));
        $builtFromTheForm = $this->buildMapConfigBuilder($storedPivotMap, $httpClient)->buildMapConfig(self::MAP_NAME)->geolocatableObjects;
        $builtFromTheJson = $this->buildMapConfigBuilder(['mapName' => self::MAP_NAME, 'objects' => [self::DOCUMENTED_OBJECT]], $httpClient)->buildMapConfig(self::MAP_NAME)->geolocatableObjects;

        $this->assertCount(1, $builtFromTheForm);
        $this->assertEquals(
            array_map($this->describeDefinitionOfObject(...), $builtFromTheJson),
            array_map($this->describeDefinitionOfObject(...), $builtFromTheForm),
        );
        $this->assertEquals(
            $builtFromTheJson[0]->extractCoordinates($builtFromTheJson[0]->requestGeolocationSource())->latitude,
            $builtFromTheForm[0]->extractCoordinates($builtFromTheForm[0]->requestGeolocationSource())->latitude,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function describeDefinitionOfObject(GeolocatableObjectInterface $geolocatableObject): array
    {
        $this->assertInstanceOf(GeolocatableObject::class, $geolocatableObject);

        return [
            'name' => $geolocatableObject->name,
            'url' => $geolocatableObject->url,
            'method' => $geolocatableObject->method,
            'queryParams' => $geolocatableObject->queryParams,
            'latitudeJsonPath' => $geolocatableObject->latitudeJsonPath,
            'longitudeJsonPath' => $geolocatableObject->longitudeJsonPath,
            'sandbox' => $geolocatableObject->sandbox,
            'definitionFingerprint' => $geolocatableObject->definitionFingerprint,
        ];
    }

    /**
     * @param array<string, mixed> $pivotMap
     */
    private function buildMapConfigBuilder(array $pivotMap, MockHttpClient $httpClient): MapConfigBuilder
    {
        return new MapConfigBuilder(new JsonMapConfigurationSource([$pivotMap]), $httpClient, new FrenchHolidayCalculator(), new NullLogger(), new PivotMapConfigurationValidator(Validation::createValidator()), new Clock());
    }

    private function submitDocumentedObjectThroughTheForm(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/admin/maps/' . self::MAP_NAME . '/objects/new');
        $form = $crawler->selectButton("Créer l'objet")->form();
        $phpValues = $form->getPhpValues();
        $phpValues['geolocated_object'] = [
            ...$phpValues['geolocated_object'],
            'name' => self::DOCUMENTED_OBJECT['name'],
            'sourceType' => 'http',
            'url' => self::DOCUMENTED_OBJECT['url'],
            'queryParameters' => [
                ['key' => 'device_id', 'value' => 'your_device_id'],
                ['key' => 'api_key', 'value' => 'your_api_key'],
            ],
            'latitudeJsonPath' => self::DOCUMENTED_OBJECT['latitude_json_path'],
            'longitudeJsonPath' => self::DOCUMENTED_OBJECT['longitude_json_path'],
        ];

        $client->request('POST', $form->getUri(), $phpValues);
    }

    private function createLoggedInAdministrationClientWithAnEmptyMap(): KernelBrowser
    {
        return $this->createLoggedInAdministrationClientWithMaps([['mapName' => self::MAP_NAME]]);
    }
}
