<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Form\ExpiredFormMessage;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationGeolocatedObjectDeleteTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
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

        $crawler = $client->request('GET', $this->deleteUrl('fleet', 'Van'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Supprimer l\'objet « Van » de la carte « fleet » ?');
        self::assertSelectorTextContains('main p', 'Son marqueur disparaît des pages publiques ouvertes à leur prochain rafraîchissement.');
        $this->assertSame(self::DELETE_BUTTON_LABEL, $crawler->filter('form button.danger')->text());
        $this->assertSame('/admin/maps/fleet/objects', $crawler->selectLink('Annuler')->attr('href'));
        $this->assertSame('Annuler', $crawler->filter('.button-row.align-end')->children('a, button, form')->first()->text());
        $this->assertSame(3, $this->countRows('geolocated_object_definition'));
    }

    public function testObjectsPageLinksToTheConfirmationPageOfEachObject(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);

        $crawler = $client->request('GET', '/admin/maps/fleet/objects');

        $deleteLinkOfVan = $crawler->filter('ol[data-geolocated-object-list] a[href$="/delete"]')->eq(1);
        $this->assertSame($this->deleteUrl('fleet', 'Van'), $deleteLinkOfVan->attr('href'));
        $this->assertStringContainsString("l'objet Van", $deleteLinkOfVan->text());
    }

    public function testObjectsPageHoldsTheDeleteConfirmationOfEachObjectInADialog(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET_WITH_THREE_OBJECTS]);
        $vanId = $this->fetchObjectId('Van');

        $crawler = $client->request('GET', '/admin/maps/fleet/objects');

        $deleteLink = $crawler->filter('a[data-confirmation-dialog="delete-geolocated-object-dialog-' . $vanId . '"]');
        $this->assertSame($this->deleteUrl('fleet', 'Van'), $deleteLink->attr('href'));
        $dialog = $crawler->filter('dialog#delete-geolocated-object-dialog-' . $vanId);
        $this->assertCount(1, $dialog);
        $this->assertSame('delete-geolocated-object-dialog-' . $vanId . '-title', $dialog->attr('aria-labelledby'));
        $this->assertSame('Supprimer l\'objet « Van » de la carte « fleet » ?', $dialog->filter('h2')->text());
        $this->assertSame('Son marqueur disparaît des pages publiques ouvertes à leur prochain rafraîchissement.', $dialog->filter('p')->text());
        $firstControl = $dialog->filter('.button-row.align-end')->children('a, button, form')->first();
        $this->assertSame('Annuler', $firstControl->text());
        $this->assertTrue($firstControl->matches('button[autofocus][data-confirmation-dialog-close]'));
        $this->assertSame(3, $this->countRows('geolocated_object_definition'));

        $client->submit($dialog->selectButton(self::DELETE_BUTTON_LABEL)->form());

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(2, $this->countRows('geolocated_object_definition'));
    }

    public function testObjectNameContainingHtmlIsEscapedInTheDialogOfTheObjectsPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [['name' => '<b>x</b>', 'enable_sandbox' => true]]],
        ]);

        $crawler = $client->request('GET', '/admin/maps/fleet/objects');

        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('dialog b'));
        $this->assertSame('Supprimer l\'objet « <b>x</b> » de la carte « fleet » ?', $crawler->filter('dialog[id^="delete-geolocated-object-dialog-"] h2')->text());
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

        self::assertResponseRedirects('/admin/maps/fleet/objects', 303);
        $mapPageCrawler = $client->followRedirect();
        $this->assertStringContainsString('L\'objet « Truck » a été supprimé de la carte « fleet ».', $mapPageCrawler->filter('[role="status"]')->text());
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

        $newObjectCrawler = $client->request('GET', '/admin/maps/fleet/objects/new');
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

        self::assertResponseRedirects('/admin/maps/fleet/objects', 303);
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
        self::assertSelectorTextContains('p[role="alert"]', ExpiredFormMessage::TEXT);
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
        $urlOfVanThroughAnotherMap = '/admin/maps/other_map/objects/' . $this->fetchObjectId('Van') . '/delete';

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

        $client->request('GET', '/admin/maps/fleet/objects/999/delete');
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

        $client->request('GET', '/admin/maps/fleet/objects/1/delete');
        self::assertResponseRedirects('/admin/login');

        $client->request('POST', '/admin/maps/fleet/objects/1/delete');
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
        return '/admin/maps/' . $mapName . '/objects/' . $this->fetchObjectId($objectName) . '/delete';
    }

    private function fetchObjectId(string $objectName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', [$objectName]);
    }
}
