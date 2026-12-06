<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

class AdministrationMapDeleteTest extends WebTestCase
{
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testConfirmationPageShowsTheNameAndTheCountsAndDeletesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();

        $crawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId('fleet') . '/delete');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Supprimer la carte « fleet » ?');
        self::assertSelectorTextContains('main p', '1 objet géolocalisé');
        self::assertSelectorTextContains('main p', '2 règles horaires');
        self::assertSelectorTextContains('main p', '/fleet répondra 404');
        $this->assertSame('Supprimer définitivement', $crawler->filter('form button.danger')->text());
        $this->assertSame('/admin', $crawler->selectLink('Annuler')->attr('href'));
        $this->assertSame(2, $this->countRows('map_definition'));
    }

    public function testDeletionWithTheTokenOfTheConfirmationPageRemovesTheMapItsRulesAndItsObjects(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        $fleetId = $this->fetchMapId('fleet');
        $client->request('GET', '/fleet');
        self::assertResponseIsSuccessful();

        $crawler = $client->request('GET', '/admin/maps/' . $fleetId . '/delete');
        $client->submit($crawler->selectButton('Supprimer définitivement')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin');
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('p[role="status"]', 'La carte « fleet » a été supprimée.');
        $this->assertCount(0, $crawler->filter('tbody th:contains("fleet")'));

        $client->request('GET', '/fleet');
        self::assertResponseStatusCodeSame(404);
        $this->assertSame(1, $this->countRows('map_definition'));
        $this->assertSame(1, $this->countRows('time_rule_definition'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
        $this->assertSame(0, (int) $this->getDatabaseConnection()->fetchOne(
            'SELECT COUNT(*) FROM time_rule_definition WHERE map_definition_id = ?',
            [$fleetId],
        ));
        $client->request('GET', '/other_map');
        self::assertResponseIsSuccessful();
    }

    public function testDeletionWithoutTokenIsRefusedAndKeepsEverything(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        $fleetId = $this->fetchMapId('fleet');

        $client->request('POST', '/admin/maps/' . $fleetId . '/delete');

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/maps/' . $fleetId . '/delete');
        $client->followRedirect();
        self::assertSelectorTextContains('p[role="alert"]', 'La suppression a été refusée : le formulaire a expiré. Recommencez.');
        $this->assertNothingWasDeleted();
    }

    public function testDeletionWithAWrongTokenIsRefusedAndKeepsEverything(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        $fleetId = $this->fetchMapId('fleet');

        $client->request('POST', '/admin/maps/' . $fleetId . '/delete', ['_token' => 'forged']);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/maps/' . $fleetId . '/delete');
        $this->assertNothingWasDeleted();
    }

    public function testTokenOfAnotherMapDoesNotDeleteThisMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        $otherMapCrawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId('other_map') . '/delete');
        $otherMapToken = $otherMapCrawler->filter('input[name="_token"]')->attr('value');

        $client->request('POST', '/admin/maps/' . $this->fetchMapId('fleet') . '/delete', ['_token' => $otherMapToken]);

        self::assertResponseStatusCodeSame(303);
        $this->assertNothingWasDeleted();
    }

    public function testMapWhoseObjectsCannotBeDecryptedCanBeDeleted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => 'secret']]],
            ],
        ]);
        $this->alterStoredQueryParameters('Van');

        $crawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId('fleet') . '/delete');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Supprimer définitivement')->form());

        self::assertResponseRedirects('/admin');
        $this->assertSame(0, $this->countRows('map_definition'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    public function testDeleteOfAnUnknownMapAnswersNotFound(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $client->request('GET', '/admin/maps/999/delete');
        self::assertResponseStatusCodeSame(404);

        $client->request('POST', '/admin/maps/999/delete', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testMapNameContainingHtmlIsEscapedOnTheConfirmationPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => '<b>x</b>']]);

        $crawler = $client->request('GET', '/admin/maps/' . $this->fetchMapId('<b>x</b>') . '/delete');

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', (string) $client->getResponse()->getContent());
        $this->assertCount(0, $crawler->filter('main b'));
    }

    public function testDeletePageRequiresAuthentication(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request('GET', '/admin/maps/1/delete');
        self::assertResponseRedirects('/admin/login');

        $client->request('POST', '/admin/maps/1/delete');
        self::assertResponseRedirects('/admin/login');
    }

    public function testListLinksToTheConfirmationPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        $fleetId = $this->fetchMapId('fleet');

        $crawler = $client->request('GET', '/admin');

        $this->assertSame(
            '/admin/maps/' . $fleetId . '/delete',
            $crawler->filter('tbody a[href$="/' . $fleetId . '/delete"]')->attr('href'),
        );
    }

    private function assertNothingWasDeleted(): void
    {
        $this->assertSame(2, $this->countRows('map_definition'));
        $this->assertSame(3, $this->countRows('time_rule_definition'));
        $this->assertSame(1, $this->countRows('geolocated_object_definition'));
    }

    private function createLoggedInAdministrationClientWithTwoMaps(): KernelBrowser
    {
        return $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00'],
                    ['days' => ['Sunday'], 'startTime' => 'closed'],
                ],
                'objects' => [['name' => 'Sandbox car', 'enable_sandbox' => true]],
            ],
            [
                'mapName' => 'other_map',
                'time_ranges' => [['days' => ['Monday'], 'startTime' => 'open']],
            ],
        ]);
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
