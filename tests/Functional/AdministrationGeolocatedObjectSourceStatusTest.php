<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Model\GeolocationSourceStatus;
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
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

class AdministrationGeolocatedObjectSourceStatusTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string QUERY_PARAMETER_VALUE = 'STORED-SECRET-4f9a';

    private const array FLEET = [
        'mapName' => 'fleet',
        'objects' => [
            [
                'name' => 'Truck',
                'url' => 'https://api.example.com/truck',
                'query_params' => ['apikey' => self::QUERY_PARAMETER_VALUE],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ],
            ['name' => 'Scooter', 'enable_sandbox' => true],
        ],
    ];

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testEachObjectShowsItsSourceTypeAndNoPositionBeforeAnyVisit(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET]);

        $crawler = $client->request('GET', $this->objectsUrl());

        self::assertResponseIsSuccessful();
        $this->assertSame('Source HTTP', $this->findRowOf($crawler, 'Truck')->filter('[data-geolocated-object-source-type]')->text());
        $this->assertSame('Simulation', $this->findRowOf($crawler, 'Scooter')->filter('[data-geolocated-object-source-type]')->text());
        $this->assertSame('Aucune position reçue', $this->findRowOf($crawler, 'Truck')->filter('[data-geolocated-object-source-state]')->text());
        $this->assertSame('Aucune position reçue', $this->findRowOf($crawler, 'Scooter')->filter('[data-geolocated-object-source-state]')->text());
        $this->assertCount(2, $crawler->filter('.source-state-waiting[data-geolocated-object-source-state]'));
    }

    public function testOrderOfTheMarkersIsNoLongerPromised(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET]);

        $crawler = $client->request('GET', $this->objectsUrl());

        $this->assertStringNotContainsString("dans l'ordre de cette liste", $crawler->filter('main')->text());
        $this->assertStringContainsString("Un nouvel objet s'ajoute à la fin de la liste.", $crawler->filter('main')->text());
    }

    public function testReceivedPositionIsShownWithItsAge(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET], keepKernelBetweenRequests: true);
        $receivedAt = new DateTimeImmutable('2026-03-10 10:00:00');
        static::mockTime($receivedAt);
        $this->programSource($client, 200);

        $this->refreshPublicPage($client);
        $crawler = $client->request('GET', $this->objectsUrl());

        $truckState = $this->findRowOf($crawler, 'Truck')->filter('[data-geolocated-object-source-state]');
        $this->assertSame("Position reçue il y a moins d'une minute", $truckState->text());
        $this->assertSame($receivedAt->getTimestamp(), (new DateTimeImmutable((string) $truckState->filter('time')->attr('datetime')))->getTimestamp());
        $this->assertCount(2, $crawler->filter('.source-state-receiving[data-geolocated-object-source-state]'));
        $this->assertSame("Position reçue il y a moins d'une minute", $this->findRowOf($crawler, 'Scooter')->filter('[data-geolocated-object-source-state]')->text());
    }

    public function testFailingSourceShowsItsCauseAndSinceAndNeverTheRequest(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET], keepKernelBetweenRequests: true);
        static::mockTime(new DateTimeImmutable('2026-03-10 10:00:00'));
        $this->programSource($client, 401);
        $publicPage = $this->refreshPublicPage($client);
        static::mockTime(new DateTimeImmutable('2026-03-10 10:12:00'));
        $publicPage->call('refreshMap');

        $crawler = $client->request('GET', $this->objectsUrl());

        $truckState = $this->findRowOf($crawler, 'Truck')->filter('[data-geolocated-object-source-state]');
        $this->assertSame('Statut HTTP 401 depuis 12 min', $truckState->text());
        $this->assertCount(1, $crawler->filter('.source-state-failing[data-geolocated-object-source-state]'));
        $this->assertStringNotContainsString(self::QUERY_PARAMETER_VALUE, (string) $client->getResponse()->getContent());
        $this->assertStringNotContainsString('api.example.com', (string) $client->getResponse()->getContent());
    }

    public function testObjectThatCannotBeDecryptedStaysListedWithItsTypeAndState(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET]);
        $this->alterStoredQueryParameters('Truck');

        $crawler = $client->request('GET', $this->objectsUrl());

        self::assertResponseIsSuccessful();
        $truckRow = $this->findRowOf($crawler, 'Truck');
        $this->assertSame('Source HTTP', $truckRow->filter('[data-geolocated-object-source-type]')->text());
        $this->assertSame('Aucune position reçue', $truckRow->filter('[data-geolocated-object-source-state]')->text());
    }

    public function testRenamingAnObjectKeepsItsStatus(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET], keepKernelBetweenRequests: true);
        $this->programSource($client, 401);
        $this->refreshPublicPage($client);
        $this->assertTrue($this->findStatus('Truck')?->isFailing());

        $editCrawler = $client->request('GET', '/admin/maps/fleet/objects/' . $this->fetchObjectId('Truck') . '/edit');
        $form = $editCrawler->selectButton("Enregistrer l'objet")->form();
        $form['geolocated_object[name]'] = 'Heavy truck';
        $client->submit($form);

        self::assertResponseStatusCodeSame(303);
        $this->assertTrue($this->findStatus('Heavy truck')?->isFailing());
        $crawler = $client->request('GET', $this->objectsUrl());
        $this->assertStringStartsWith('Statut HTTP 401', $this->findRowOf($crawler, 'Heavy truck')->filter('[data-geolocated-object-source-state]')->text());
    }

    public function testChangingTheUrlOfAnObjectShowsNoPositionReceived(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET], keepKernelBetweenRequests: true);
        $this->programSource($client, 401);
        $this->refreshPublicPage($client);
        $this->assertTrue($this->findStatus('Truck')?->isFailing());

        $editCrawler = $client->request('GET', '/admin/maps/fleet/objects/' . $this->fetchObjectId('Truck') . '/edit');
        $form = $editCrawler->selectButton("Enregistrer l'objet")->form();
        $form['geolocated_object[url]'] = 'https://api.example.com/other-truck';
        $client->submit($form);

        self::assertResponseStatusCodeSame(303);
        $this->assertNull($this->findStatus('Truck'));
        $crawler = $client->request('GET', $this->objectsUrl());
        $this->assertSame('Aucune position reçue', $this->findRowOf($crawler, 'Truck')->filter('[data-geolocated-object-source-state]')->text());
    }

    public function testObjectDeletedThenCreatedAgainUnderTheSameNameShowsNoPositionReceived(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET], keepKernelBetweenRequests: true);
        $this->programSource($client, 401);
        $this->refreshPublicPage($client);
        $this->assertTrue($this->findStatus('Truck')?->isFailing());

        $deleteCrawler = $client->request('GET', '/admin/maps/fleet/objects/' . $this->fetchObjectId('Truck') . '/delete');
        $client->submit($deleteCrawler->selectButton('Supprimer définitivement')->form());
        $newObjectCrawler = $client->request('GET', '/admin/maps/fleet/objects/new');
        $newObjectForm = $newObjectCrawler->selectButton("Créer l'objet")->form();
        $submittedValues = $newObjectForm->getPhpValues();
        $submittedValues['geolocated_object'] = [
            ...$submittedValues['geolocated_object'],
            'name' => 'Truck',
            'sourceType' => 'http',
            'url' => 'https://api.example.com/truck',
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ];
        $client->request('POST', $newObjectForm->getUri(), $submittedValues);

        self::assertResponseStatusCodeSame(303);
        $this->assertNull($this->findStatus('Truck'));
        $crawler = $client->request('GET', $this->objectsUrl());
        $this->assertSame('Aucune position reçue', $this->findRowOf($crawler, 'Truck')->filter('[data-geolocated-object-source-state]')->text());
    }

    private function objectsUrl(): string
    {
        return '/admin/maps/fleet/objects';
    }

    private function findRowOf(Crawler $crawler, string $objectName): Crawler
    {
        $row = $crawler->filter('ol[data-geolocated-object-list] li')->reduce(
            static fn (Crawler $candidate): bool => $candidate->filter('[data-geolocated-object-name]')->text() === $objectName,
        );
        $this->assertCount(1, $row, sprintf('Row of "%s" not found.', $objectName));

        return $row;
    }

    private function programSource(KernelBrowser $client, int $httpStatusCode): void
    {
        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);

        $programmableHttpClient->respondWith(
            static fn (): MockResponse => 200 === $httpStatusCode
                ? new MockResponse(json_encode(['lat' => 48.1, 'lng' => 2.1], JSON_THROW_ON_ERROR))
                : new MockResponse('', ['http_code' => $httpStatusCode]),
        );
    }

    private function refreshPublicPage(KernelBrowser $client): TestLiveComponent
    {
        $visitorClient = new KernelBrowser($client->getKernel());
        $visitorClient->disableReboot();
        $publicPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient);
        $publicPage->call('refreshMap');

        return $publicPage;
    }

    private function findStatus(string $objectName): ?GeolocationSourceStatus
    {
        $statusStore = static::getContainer()->get(GeolocationSourceStatusStore::class);
        $this->assertInstanceOf(GeolocationSourceStatusStore::class, $statusStore);

        return $statusStore->find($this->fetchSourceRevision('fleet', $objectName));
    }

    private function fetchObjectId(string $objectName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', [$objectName]);
    }
}
