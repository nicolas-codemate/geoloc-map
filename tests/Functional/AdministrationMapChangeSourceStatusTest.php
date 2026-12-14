<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\GeolocationSourceStatusStore;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\ProgrammableHttpClient;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationMapChangeSourceStatusTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string OBJECT_NAME = 'Car';

    private const string DELETED_MAP_NAME = 'deleted_fleet';

    private const string RENAMED_MAP_NAME = 'renamed_fleet';

    private const string NAME_AFTER_RENAME = 'renamed_fleet_old';

    private const array STATES_OF_AN_OBJECT_NOBODY_DISPLAYED_YET = [
        'state of the object in the objects list' => 'Aucune position reçue',
        'sources badge in the map header' => "Sources\u{202F}: aucune position reçue",
        'Sources column of the map list' => 'Aucune position reçue',
    ];

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testObjectOfAMapRecreatedUnderTheNameOfADeletedMapHasNoSourceStateBeforeAnyVisit(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMapWithOneHttpObject(self::DELETED_MAP_NAME)]);
        $this->recordAFailureThenLetThreeDaysPass($client, self::DELETED_MAP_NAME);

        $this->deleteMapThroughTheAdministration($client, self::DELETED_MAP_NAME);
        $this->createMapWithOneHttpObjectThroughTheAdministration($client, self::DELETED_MAP_NAME);

        $this->assertSame(
            self::STATES_OF_AN_OBJECT_NOBODY_DISPLAYED_YET,
            $this->readSourceStatesShownByTheAdministration($client, self::DELETED_MAP_NAME),
        );
    }

    public function testObjectOfAMapCreatedUnderTheFormerNameOfARenamedMapHasNoSourceStateBeforeAnyVisit(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMapWithOneHttpObject(self::RENAMED_MAP_NAME)]);
        $this->recordAFailureThenLetThreeDaysPass($client, self::RENAMED_MAP_NAME);

        $this->renameMapThroughTheAdministration($client, self::RENAMED_MAP_NAME, self::NAME_AFTER_RENAME);
        $this->createMapWithOneHttpObjectThroughTheAdministration($client, self::RENAMED_MAP_NAME);

        $this->assertSame(
            self::STATES_OF_AN_OBJECT_NOBODY_DISPLAYED_YET,
            $this->readSourceStatesShownByTheAdministration($client, self::RENAMED_MAP_NAME),
        );
    }

    public function testRenamedMapKeepsTheSourceStatesOfItsObjects(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([$this->buildMapWithOneHttpObject(self::RENAMED_MAP_NAME)]);
        $this->recordAFailureThenLetThreeDaysPass($client, self::RENAMED_MAP_NAME);
        $statesBeforeRename = $this->readSourceStatesShownByTheAdministration($client, self::RENAMED_MAP_NAME);

        $this->renameMapThroughTheAdministration($client, self::RENAMED_MAP_NAME, self::NAME_AFTER_RENAME);

        $statesAfterRename = $this->readSourceStatesShownByTheAdministration($client, self::NAME_AFTER_RENAME);
        $this->assertNotSame(self::STATES_OF_AN_OBJECT_NOBODY_DISPLAYED_YET, $statesAfterRename);
        $this->assertSame($statesBeforeRename, $statesAfterRename);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMapWithOneHttpObject(string $mapName): array
    {
        return [
            'mapName' => $mapName,
            'objects' => [
                [
                    'name' => self::OBJECT_NAME,
                    'url' => 'https://api.example.com/first-car',
                    'query_params' => ['apikey' => 'first-key'],
                    'latitude_json_path' => 'lat',
                    'longitude_json_path' => 'lng',
                ],
            ],
        ];
    }

    private function recordAFailureThenLetThreeDaysPass(KernelBrowser $client, string $mapName): void
    {
        static::mockTime(new DateTimeImmutable('2026-03-10 10:00:00'));
        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);
        $programmableHttpClient->respondWith(static fn (): MockResponse => new MockResponse('', ['http_code' => 401]));

        $visitorClient = new KernelBrowser($client->getKernel());
        $visitorClient->disableReboot();
        $this->createLiveComponent('MapLive', ['mapName' => $mapName], $visitorClient)->call('refreshMap');

        $statusStore = static::getContainer()->get(GeolocationSourceStatusStore::class);
        $this->assertInstanceOf(GeolocationSourceStatusStore::class, $statusStore);
        $this->assertTrue($statusStore->find($this->fetchSourceRevision($mapName, self::OBJECT_NAME))?->isFailing(), 'The public visit must have recorded the failure of the source.');

        static::mockTime(new DateTimeImmutable('2026-03-13 10:00:00'));
    }

    private function deleteMapThroughTheAdministration(KernelBrowser $client, string $mapName): void
    {
        $deleteCrawler = $client->request('GET', '/admin/maps/' . $mapName . '/delete');
        $client->submit($deleteCrawler->selectButton('Supprimer la carte')->form());

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(0, $this->countRows('map_definition'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    private function renameMapThroughTheAdministration(KernelBrowser $client, string $nameBeforeRename, string $nameAfterRename): void
    {
        $editCrawler = $client->request('GET', '/admin/maps/' . $nameBeforeRename . '/edit');
        $editForm = $editCrawler->selectButton('Enregistrer')->form(['map_settings[name]' => $nameAfterRename]);
        $editForm['map_settings[renameConfirmed]']->tick();
        $client->submit($editForm);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(0, $this->fetchMapId($nameBeforeRename));
        $this->assertNotSame(0, $this->fetchMapId($nameAfterRename));
    }

    private function createMapWithOneHttpObjectThroughTheAdministration(KernelBrowser $client, string $mapName): void
    {
        $newMapCrawler = $client->request('GET', '/admin/maps/new');
        $client->submit($newMapCrawler->selectButton('Créer la carte')->form(['map_settings[name]' => $mapName]));
        self::assertResponseStatusCodeSame(303);

        $newObjectCrawler = $client->request('GET', '/admin/maps/' . $mapName . '/objects/new');
        $newObjectForm = $newObjectCrawler->selectButton("Créer l'objet")->form();
        $submittedValues = $newObjectForm->getPhpValues();
        $submittedValues['geolocated_object'] = [
            ...$submittedValues['geolocated_object'],
            'name' => self::OBJECT_NAME,
            'url' => 'https://api.example.com/replacement-car',
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ];
        $client->request('POST', $newObjectForm->getUri(), $submittedValues);
        self::assertResponseStatusCodeSame(303);
    }

    /**
     * @return array<string, string>
     */
    private function readSourceStatesShownByTheAdministration(KernelBrowser $client, string $mapName): array
    {
        $objectsCrawler = $client->request('GET', '/admin/maps/' . $mapName . '/objects');
        self::assertResponseIsSuccessful();
        $objectRow = $objectsCrawler->filter('ol[data-geolocated-object-list] li')->reduce(
            static fn (Crawler $candidate): bool => $candidate->filter('[data-geolocated-object-name]')->text() === self::OBJECT_NAME,
        );
        $this->assertCount(1, $objectRow);

        $mapListCrawler = $client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $mapRow = $mapListCrawler->filter('tbody tr')->reduce(
            static fn (Crawler $candidate): bool => $candidate->filter('th .map-list-name')->text() === $mapName,
        );
        $this->assertCount(1, $mapRow);

        return [
            'state of the object in the objects list' => $objectRow->filter('[data-geolocated-object-source-state]')->text(),
            'sources badge in the map header' => $objectsCrawler->filter('[data-map-sources-state]')->text(),
            'Sources column of the map list' => $mapRow->filter('[data-map-sources-state]')->text(),
        ];
    }
}
