<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationGeolocatedObjectDeleteTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use TemporarySqliteDatabaseTrait;

    private const string DELETE_BUTTON_LABEL = 'Supprimer définitivement';

    private const array FLEET_WITH_THREE_OBJECTS = [
        'mapName' => 'fleet',
        'objects' => [
            ['name' => 'Truck', 'enable_sandbox' => true],
            ['name' => 'Van', 'enable_sandbox' => true],
            ['name' => 'Bike', 'enable_sandbox' => true],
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

    public function testConfirmationPageShowsTheNamesAndDeletesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);
        $mapId = $this->fetchMapId('fleet');

        $crawler = $client->request('GET', $this->deleteUrl('fleet', 'Van'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Supprimer l\'objet « Van » de la carte « fleet » ?');
        self::assertSelectorTextContains('main p', 'Son marqueur disparaît des pages publiques ouvertes à leur prochain rafraîchissement.');
        $this->assertSame(self::DELETE_BUTTON_LABEL, $crawler->filter('form button.danger')->text());
        $this->assertSame('/admin/maps/' . $mapId . '/edit', $crawler->selectLink('Annuler')->attr('href'));
        $this->assertSame(3, $this->countRows('geolocated_object_definition'));
    }

    public function testMapPageLinksToTheConfirmationPageOfEachObject(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);

        $crawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId('fleet') . '/edit');

        $deleteLinkOfVan = $crawler->filter('ol[data-geolocated-object-list] a[href$="/delete"]')->eq(1);
        $this->assertSame($this->deleteUrl('fleet', 'Van'), $deleteLinkOfVan->attr('href'));
        $this->assertStringContainsString("l'objet Van", $deleteLinkOfVan->text());
    }

    public function testDeletionMakesTheMarkerDisappearAtTheNextRefreshOfAnOpenPageAndKeepsTheOtherObjects(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([[
            'mapName' => 'fleet',
            'custom_message' => 'Véhicule non disponible',
            'objects' => [['name' => 'Truck', 'enable_sandbox' => true]],
        ]]);
        $visitorClient = new KernelBrowser($client->getKernel());
        $openPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient);
        $this->assertTrue($openPage->call('refreshMap')->component()->hasMarkers);

        $crawler = $client->request('GET', $this->deleteUrl('fleet', 'Truck'));
        $client->submit($crawler->selectButton(self::DELETE_BUTTON_LABEL)->form());

        self::assertResponseRedirects('/admin/maps/' . $this->fetchMapId('fleet') . '/edit', 303);
        $mapPageCrawler = $client->followRedirect();
        $this->assertStringContainsString('L\'objet « Truck » a été supprimé de la carte « fleet ».', $mapPageCrawler->filter('[role="status"]')->text());
        $this->assertFalse($openPage->call('refreshMap')->component()->hasMarkers);
    }

    public function testOtherObjectsAndTheirPositionsAreKept(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);

        $crawler = $client->request('GET', $this->deleteUrl('fleet', 'Van'));
        $client->submit($crawler->selectButton(self::DELETE_BUTTON_LABEL)->form());

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([['Truck', 0], ['Bike', 2]], $this->fetchStoredNamesAndPositions());
    }

    public function testObjectAddedAfterDeletingAMiddleOneGoesLast(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);
        $crawler = $client->request('GET', $this->deleteUrl('fleet', 'Van'));
        $client->submit($crawler->selectButton(self::DELETE_BUTTON_LABEL)->form());

        $newObjectCrawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId('fleet') . '/objects/new');
        $newObjectForm = $newObjectCrawler->selectButton("Créer l'objet")->form();
        $phpValues = $newObjectForm->getPhpValues();
        $phpValues['geolocated_object'] = [...$phpValues['geolocated_object'], 'name' => 'Scooter', 'sourceType' => 'sandbox'];
        $client->request('POST', $newObjectForm->getUri(), $phpValues);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([['Truck', 0], ['Bike', 2], ['Scooter', 3]], $this->fetchStoredNamesAndPositions());
    }

    public function testObjectThatCannotBeDecryptedCanBeDeleted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => ['apikey' => 'secret']]]],
        ]);
        $this->alterStoredQueryParameters('Truck');

        $crawler = $client->request('GET', $this->deleteUrl('fleet', 'Truck'));
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton(self::DELETE_BUTTON_LABEL)->form());

        self::assertResponseRedirects('/admin/maps/' . $this->fetchMapId('fleet') . '/edit', 303);
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
        $this->assertSame(1, $this->countRows('map_definition'));
    }

    public function testDeletionWithoutTokenIsRefusedAndDeletesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);
        $deleteUrl = $this->deleteUrl('fleet', 'Van');

        $client->request('POST', $deleteUrl);

        self::assertResponseRedirects($deleteUrl, 303);
        $client->followRedirect();
        self::assertSelectorTextContains('p[role="alert"]', 'La suppression a été refusée : le formulaire a expiré. Recommencez.');
        $this->assertSame(3, $this->countRows('geolocated_object_definition'));
    }

    public function testTokenOfAnotherObjectDoesNotDeleteThisObject(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);
        $truckCrawler = $client->request('GET', $this->deleteUrl('fleet', 'Truck'));
        $truckToken = $truckCrawler->filter('input[name="_token"]')->attr('value');

        $client->request('POST', $this->deleteUrl('fleet', 'Van'), ['_token' => $truckToken]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(3, $this->countRows('geolocated_object_definition'));
    }

    public function testObjectOfAnotherMapAnswersNotFoundAndIsNotDeleted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            self::FLEET_WITH_THREE_OBJECTS,
            ['mapName' => 'other_map'],
        ]);
        $urlOfVanThroughAnotherMap = '/admin/maps/' . $this->fetchMapId('other_map') . '/objects/' . $this->fetchObjectId('Van') . '/delete';

        $client->request('GET', $urlOfVanThroughAnotherMap);
        self::assertResponseStatusCodeSame(404);

        $crawler = $client->request('GET', $this->deleteUrl('fleet', 'Van'));
        $validToken = $crawler->filter('input[name="_token"]')->attr('value');
        $client->request('POST', $urlOfVanThroughAnotherMap, ['_token' => $validToken]);
        self::assertResponseStatusCodeSame(404);
        $this->assertSame(3, $this->countRows('geolocated_object_definition'));
    }

    public function testUnknownObjectAnswersNotFound(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);
        $mapId = $this->fetchMapId('fleet');

        $client->request('GET', '/admin/maps/' . $mapId . '/objects/999/delete');
        self::assertResponseStatusCodeSame(404);

        $client->request('POST', '/admin/maps/999/objects/999/delete', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testObjectNameContainingHtmlIsEscapedOnTheConfirmationPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [['name' => '<b>x</b>', 'enable_sandbox' => true]]],
        ]);

        $crawler = $client->request('GET', $this->deleteUrl('fleet', '<b>x</b>'));

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', (string) $client->getResponse()->getContent());
        $this->assertCount(0, $crawler->filter('main b'));
    }

    public function testDeletePageRequiresAuthentication(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request('GET', '/admin/maps/1/objects/1/delete');
        self::assertResponseRedirects('/admin/login');

        $client->request('POST', '/admin/maps/1/objects/1/delete');
        self::assertResponseRedirects('/admin/login');
    }

    /**
     * @return list<array{string, int}>
     */
    private function fetchStoredNamesAndPositions(): array
    {
        $rows = $this->getDatabaseConnection()->fetchAllNumeric('SELECT name, position FROM geolocated_object_definition ORDER BY position');

        return array_map(static fn (array $row): array => [(string) $row[0], (int) $row[1]], $rows);
    }

    private function deleteUrl(string $mapName, string $objectName): string
    {
        return '/admin/maps/' . $this->fetchMapId($mapName) . '/objects/' . $this->fetchObjectId($objectName) . '/delete';
    }

    private function fetchObjectId(string $objectName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', [$objectName]);
    }

    private function fetchMapId(string $mapName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM map_definition WHERE name = ?', [$mapName]);
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function createLoggedInAdministrationClientWithMaps(array $pivotMapConfigurations): KernelBrowser
    {
        $this->useTemporarySqliteDatabase('database');
        $adminPasswordHash = self::hashAdminPassword();
        $this->replaceAdminPasswordHashEnvironmentValue($adminPasswordHash);
        $this->createDatabaseSchema(self::bootKernel());
        $this->storeMapConfigurations($pivotMapConfigurations);
        self::ensureKernelShutdown();

        $client = static::createClient();
        $client->loginUser(new InMemoryUser('admin', $adminPasswordHash, ['ROLE_ADMIN']), 'admin');

        return $client;
    }
}
