<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Service\DatabaseMapConfigurationSource;
use App\Tests\Support\ErrorSummaryAssertionsTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationGeolocatedObjectFormTest extends WebTestCase
{
    use ErrorSummaryAssertionsTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string CREATE_BUTTON_LABEL = "Créer l'objet";

    private const string SAVE_BUTTON_LABEL = "Enregistrer l'objet";

    private const string STORED_SECRET = 'STORED-SECRET-4f9a';

    private const string TYPED_SECRET = 'TYPED-SECRET-7c21';

    private const array MAP_WITHOUT_OBJECT = ['mapName' => 'fleet'];

    private const array MAP_WITH_A_SECRET_OBJECT = [
        'mapName' => 'fleet',
        'objects' => [
            [
                'name' => 'Truck',
                'url' => 'https://api.example.com/truck',
                'query_params' => ['device_id' => 'truck-42', 'apikey' => self::STORED_SECRET],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ],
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

    public function testCreatingASimulationObjectMakesItsMarkerAppearOnAnOpenPageAtItsNextRefresh(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([[...self::MAP_WITHOUT_OBJECT, 'custom_message' => 'Véhicule non disponible']]);
        $visitorClient = new KernelBrowser($client->getKernel());
        $openPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient);
        $this->assertFalse($openPage->call('refreshMap')->component()->hasMarkers);

        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));
        $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, ['name' => 'Truck', 'sourceType' => 'sandbox']);

        self::assertResponseStatusCodeSame(303);
        $this->assertTrue($openPage->call('refreshMap')->component()->hasMarkers);
    }

    public function testCreatedObjectIsStoredLastWithAFlashAndShownInTheListOfTheMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, ['name' => 'Van', 'sourceType' => 'sandbox']);

        self::assertResponseRedirects('/admin/maps/fleet/objects', 303);
        $mapPageCrawler = $client->followRedirect();
        $this->assertStringContainsString("L'objet « Van » a été ajouté à la carte « fleet ».", $mapPageCrawler->filter('[role="status"]')->text());
        $listedNames = $mapPageCrawler->filter('ol[data-geolocated-object-list] [data-geolocated-object-name]')->each(
            static fn (Crawler $nameElement): string => $nameElement->text(),
        );
        $this->assertSame(['Truck', 'Van'], $listedNames);
        $this->assertSame([['Truck', 0], ['Van', 1]], $this->fetchStoredNamesAndPositions());
    }

    public function testObjectsPageShowsAMessageWhenTheMapHasNoObject(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);

        $crawler = $client->request('GET', '/admin/maps/fleet/objects');

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('Aucun objet', $crawler->filter('main')->text());
        $this->assertSame('/admin/maps/fleet/objects/new', $crawler->selectLink('Ajouter un objet')->attr('href'));
    }

    public function testNameAlreadyUsedInTheMapIgnoringCaseIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, ['name' => 'truck', 'sourceType' => 'sandbox']);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Un objet de cette carte porte déjà ce nom.', $submittedCrawler->filter('main')->text());
        $this->assertSame(1, $this->countRows('geolocated_object_definition'));
    }

    public function testNameThatDiffersOnlyByTheCaseOfAnAccentedLetterIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [['name' => 'Élodie', 'enable_sandbox' => true], ['name' => 'Truck', 'enable_sandbox' => true]]],
        ]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, ['name' => 'élodie', 'sourceType' => 'sandbox']);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Un objet de cette carte porte déjà ce nom.', $submittedCrawler->filter('main')->text());

        $editCrawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $this->submitObjectForm($client, $editCrawler, self::SAVE_BUTTON_LABEL, ['name' => 'ÉLODIE']);
        self::assertResponseStatusCodeSame(422);

        $editCrawler = $client->request('GET', $this->editObjectUrl('fleet', 'Élodie'));
        $this->submitObjectForm($client, $editCrawler, self::SAVE_BUTTON_LABEL, ['name' => 'ÉLODIE']);
        self::assertResponseStatusCodeSame(303);
        $this->assertSame([['ÉLODIE', 0], ['Truck', 1]], $this->fetchStoredNamesAndPositions());
    }

    public function testSameNameInAnotherMapIsAccepted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT, ['mapName' => 'other']]);
        $crawler = $client->request('GET', $this->newObjectUrl('other'));

        $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, ['name' => 'Truck', 'sourceType' => 'sandbox']);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(2, $this->countRows('geolocated_object_definition'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRefusedUrls(): iterable
    {
        yield 'relative' => ['/position'];
        yield 'protocol relative' => ['//api.example.com/position'];
        yield 'ftp' => ['ftp://api.example.com/position'];
        yield 'javascript' => ['javascript:alert(1)'];
    }

    #[DataProvider('provideRefusedUrls')]
    public function testUrlThatIsNotAbsoluteHttpIsRefusedAndNothingIsStored(string $refusedUrl): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'url' => $refusedUrl,
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Saisissez une adresse absolue commençant par http:// ou https://.', $submittedCrawler->filter('main')->text());
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
        $this->assertFalse($submittedCrawler->filter('[data-unsaved-changes]')->getNode(0)->hasAttribute('hidden'));
        $this->assertTrue($submittedCrawler->filter('.save-bar [data-submission-failure]')->getNode(0)->hasAttribute('hidden'));
        $this->assertSame('true', $submittedCrawler->filter('#geolocated_object_url')->attr('aria-invalid'));
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($submittedCrawler, 'Non enregistré', 1);
        $this->assertSame('#geolocated_object_url', $submittedCrawler->filter('[data-form-error-summary] a')->attr('href'));
    }

    public function testNewObjectFormShowsNoErrorSummaryBeforeASubmit(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);

        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        self::assertResponseIsSuccessful();
        $this->assertNoErrorSummary($crawler);
    }

    public function testSimulationIsSavedWithoutUrlNorPaths(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, ['name' => 'Truck', 'sourceType' => 'sandbox']);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([['name' => 'Truck', 'enable_sandbox' => true]], $this->fetchStoredObjects('fleet'));
    }

    public function testHttpSourceWithoutPathsIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Le chemin est obligatoire pour une source HTTP.', $submittedCrawler->filter('main')->text());
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    public function testHttpObjectIsStoredWithItsParametersInOrder(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'My Vehicle',
            'url' => 'https://your-gps-api.example.com/location',
            'queryParameters' => [
                ['key' => 'device_id', 'value' => 'your_device_id'],
                ['key' => 'api_key', 'value' => 'your_api_key'],
            ],
            'latitudeJsonPath' => 'data.latitude',
            'longitudeJsonPath' => 'data.longitude',
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([
            [
                'name' => 'My Vehicle',
                'url' => 'https://your-gps-api.example.com/location',
                'query_params' => ['device_id' => 'your_device_id', 'api_key' => 'your_api_key'],
                'latitude_json_path' => 'data.latitude',
                'longitude_json_path' => 'data.longitude',
                'enable_sandbox' => false,
            ],
        ], $this->fetchStoredObjects('fleet'));
    }

    public function testDuplicateParameterKeysAreRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
            'queryParameters' => [['key' => 'device_id', 'value' => '1'], ['key' => 'device_id', 'value' => '2']],
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Deux paramètres portent la clé « device_id ».', $submittedCrawler->filter('main')->text());
    }

    public function testQueryParameterValueThatIsNotUtf8IsRefusedAndNothingIsStored(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
            'queryParameters' => [['key' => 'device_id', 'value' => "trk\xC3\x28-42"]],
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([], $this->fetchStoredObjects('fleet'));
        $this->assertSame(
            [['#geolocated_object_queryParameters_0_value', "Paramètre 1 – Valeur\u{202F}: La valeur du paramètre contient des caractères qui ne sont pas en UTF-8\u{202F}: saisissez-la de nouveau."]],
            $submittedCrawler->filter('[data-form-error-summary] a')->each(
                static fn (Crawler $link): array => [$link->attr('href'), $link->text()],
            ),
        );
        $this->assertStringNotContainsString('trk', $submittedCrawler->filter('[data-form-error-summary]')->text());
        $this->assertStringNotContainsString('trk', $submittedCrawler->filter('#geolocated_object_queryParameters_0_value_error1')->text());
    }

    public function testQueryParameterKeyThatIsNotUtf8IsRefusedAndNothingIsStored(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
            'queryParameters' => [['key' => "dev\xC3\x28ice", 'value' => '1']],
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([], $this->fetchStoredObjects('fleet'));
        $this->assertSame(
            [['#geolocated_object_queryParameters_0_key', "Paramètre 1 – Clé\u{202F}: La clé du paramètre contient des caractères qui ne sont pas en UTF-8\u{202F}: saisissez-la de nouveau."]],
            $submittedCrawler->filter('[data-form-error-summary] a')->each(
                static fn (Crawler $link): array => [$link->attr('href'), $link->text()],
            ),
        );
        $this->assertStringNotContainsString('dev', $submittedCrawler->filter('[data-form-error-summary]')->text());
        $this->assertStringNotContainsString('dev', $submittedCrawler->filter('#geolocated_object_queryParameters_0_key_error1')->text());
    }

    public function testTwoParametersRefusedForTheSameReasonAreNamedByTheirPositionInTheErrorSummary(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
            'queryParameters' => [['key' => '', 'value' => '1'], ['key' => '', 'value' => '2']],
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(
            [
                ['#geolocated_object_queryParameters_0_key', "Paramètre 1 – Clé\u{202F}: La clé du paramètre est obligatoire."],
                ['#geolocated_object_queryParameters_1_key', "Paramètre 2 – Clé\u{202F}: La clé du paramètre est obligatoire."],
            ],
            $submittedCrawler->filter('[data-form-error-summary] a')->each(
                static fn (Crawler $link): array => [$link->attr('href'), $link->text()],
            ),
        );
    }

    public function testASecretValueIsNeverSentBackToTheBrowser(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));
        $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
            'queryParameters' => [['key' => 'device_id', 'value' => 'truck-42'], ['key' => 'apikey', 'value' => self::STORED_SECRET]],
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->assertStringNotContainsString(self::STORED_SECRET, (string) $client->getResponse()->getContent());

        $mapPageCrawler = $client->followRedirect();
        $this->assertStringNotContainsString(self::STORED_SECRET, $mapPageCrawler->html());

        $editUrl = $this->editObjectUrl('fleet', 'Truck');
        $editCrawler = $client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();
        $this->assertStringNotContainsString(self::STORED_SECRET, $editCrawler->html());
        $submittedValues = $this->readSubmittedParameters($editCrawler);
        $this->assertSame('truck-42', $submittedValues[0]['value']);
        $this->assertSame('', $submittedValues[1]['value']);
        $this->assertSame('password', $editCrawler->filter('input[name="geolocated_object[queryParameters][1][value]"]')->attr('type'));
        $this->assertSame('valeur enregistrée', $editCrawler->filter('input[name="geolocated_object[queryParameters][1][value]"]')->attr('placeholder'));

        $refusedCrawler = $this->submitObjectForm($client, $editCrawler, self::SAVE_BUTTON_LABEL, [
            'name' => '',
            'queryParameters' => [['key' => 'apikey', 'value' => self::TYPED_SECRET, 'storedKey' => 'apikey']],
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->assertStringNotContainsString(self::TYPED_SECRET, $refusedCrawler->html());
        $this->assertStringNotContainsString(self::STORED_SECRET, $refusedCrawler->html());

        $client->request('GET', '/admin');
        $this->assertStringNotContainsString(self::STORED_SECRET, (string) $client->getResponse()->getContent());
    }

    public function testSavingWithoutRetypingTheSecretKeepsIt(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['name' => 'Truck renamed', 'queryParameters' => $this->readSubmittedParameters($crawler)]);

        self::assertResponseStatusCodeSame(303);
        $storedObjects = $this->fetchStoredObjects('fleet');
        $this->assertSame('Truck renamed', $storedObjects[0]['name']);
        $this->assertSame(['device_id' => 'truck-42', 'apikey' => self::STORED_SECRET], $storedObjects[0]['query_params']);
    }

    public function testRetypingTheSecretReplacesIt(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $parameters = $this->readSubmittedParameters($crawler);
        $parameters[1]['value'] = self::TYPED_SECRET;

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => $parameters]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(['device_id' => 'truck-42', 'apikey' => self::TYPED_SECRET], $this->fetchStoredObjects('fleet')[0]['query_params']);
    }

    public function testRemovingTheSecretRowRemovesTheKey(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $parameters = $this->readSubmittedParameters($crawler);

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => [$parameters[0]]]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(['device_id' => 'truck-42'], $this->fetchStoredObjects('fleet')[0]['query_params']);
    }

    public function testRenamingASecretToANonSecretKeyWithoutTheValueIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $parameters = $this->readSubmittedParameters($crawler);
        $parameters[1]['key'] = 'plain';

        $submittedCrawler = $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => $parameters]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Saisissez à nouveau la valeur', $submittedCrawler->filter('main')->text());
        $this->assertSame(self::STORED_SECRET, $this->fetchStoredObjects('fleet')[0]['query_params']['apikey']);
    }

    public function testRemovingEveryParameterStoresNoParameter(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => []]);

        self::assertResponseStatusCodeSame(303);
        $this->assertArrayNotHasKey('query_params', $this->fetchStoredObjects('fleet')[0]);
    }

    public function testSavingTheFormUnchangedKeepsTheTypedValuesOfAnImportedObject(): void
    {
        $importedObject = [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
            'query_params' => ['units' => ['metric'], 'limit' => 12, 'apikey' => self::STORED_SECRET],
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
            'enable_sandbox' => false,
        ];
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet', 'objects' => [$importedObject]]]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $parameters = $this->readSubmittedParameters($crawler);
        $this->assertSame('["metric"]', $parameters[0]['value']);
        $this->assertSame('12', $parameters[1]['value']);

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => $parameters]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([$importedObject], $this->fetchStoredObjects('fleet'));
    }

    public function testEditedImportedValueIsStoredAsAString(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => ['limit' => 12], 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng']]],
        ]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $parameters = $this->readSubmittedParameters($crawler);
        $parameters[0]['value'] = '15';

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => $parameters]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(['limit' => '15'], $this->fetchStoredObjects('fleet')[0]['query_params']);
    }

    public function testSwitchingToSimulationKeepsTheHttpFieldsSubmittedWithTheForm(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['sourceType' => 'sandbox', 'queryParameters' => $this->readSubmittedParameters($crawler)]);

        self::assertResponseStatusCodeSame(303);
        $storedObject = $this->fetchStoredObjects('fleet')[0];
        $this->assertTrue($storedObject['enable_sandbox']);
        $this->assertSame('https://api.example.com/truck', $storedObject['url']);
        $this->assertSame(self::STORED_SECRET, $storedObject['query_params']['apikey']);
    }

    public function testSimulationDropsParameterRowsWithoutKeyAndKeepsTheLastOfTwoRowsWithTheSameKey(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));
        $prototypeKeyInput = (new Crawler($crawler->filter('template[data-query-parameter-prototype]')->html()))
            ->filter('input[name="geolocated_object[queryParameters][__parameter__][key]"]');
        $this->assertNull($prototypeKeyInput->attr('required'));

        $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'sourceType' => 'sandbox',
            'queryParameters' => [
                ['key' => '', 'value' => ''],
                ['key' => 'device_id', 'value' => '1'],
                ['key' => 'device_id', 'value' => '2'],
            ],
        ]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(['device_id' => '2'], $this->fetchStoredObjects('fleet')[0]['query_params']);
    }

    public function testRefusedCreationAsksToTypeTheSecretAgainAndRefusesItEmpty(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        $refusedCrawler = $this->submitObjectForm($client, $crawler, self::CREATE_BUTTON_LABEL, [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
            'queryParameters' => [['key' => 'apikey', 'value' => self::TYPED_SECRET]],
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->assertStringNotContainsString(self::TYPED_SECRET, $refusedCrawler->html());
        $this->assertStringContainsString("Saisissez à nouveau la valeur : elle n'est pas réaffichée.", $refusedCrawler->filter('li[data-query-parameter]')->text());

        $resubmittedCrawler = $this->submitObjectForm($client, $refusedCrawler, self::CREATE_BUTTON_LABEL, [
            'queryParameters' => $this->readSubmittedParameters($refusedCrawler, self::CREATE_BUTTON_LABEL),
            'latitudeJsonPath' => 'lat',
            'longitudeJsonPath' => 'lng',
        ]);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Saisissez la valeur de ce paramètre secret.', $resubmittedCrawler->filter('li[data-query-parameter]')->text());
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    public function testRefusedEditAsksToTypeTheReplacementSecretAgain(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $parameters = $this->readSubmittedParameters($crawler);
        $parameters[1]['value'] = self::TYPED_SECRET;

        $refusedCrawler = $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['latitudeJsonPath' => '', 'queryParameters' => $parameters]);

        self::assertResponseStatusCodeSame(422);
        $secretRowText = $refusedCrawler->filter('li[data-query-parameter]')->eq(1)->text();
        $this->assertStringContainsString("Saisissez à nouveau la valeur : elle n'est pas réaffichée.", $secretRowText);
        $this->assertStringNotContainsString('Laissez vide pour conserver la valeur enregistrée.', $secretRowText);
        $this->assertStringNotContainsString(self::TYPED_SECRET, $refusedCrawler->html());
    }

    public function testASecretNestedInAnImportedValueIsNeverSentBackAndKeptWhenLeftEmpty(): void
    {
        $importedObject = [
            'name' => 'Truck',
            'url' => 'https://api.example.com/truck',
            'query_params' => ['filters' => ['api_key' => self::STORED_SECRET], 'units' => ['metric']],
            'latitude_json_path' => 'lat',
            'longitude_json_path' => 'lng',
            'enable_sandbox' => false,
        ];
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet', 'objects' => [$importedObject]]]);

        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $this->assertStringNotContainsString(self::STORED_SECRET, (string) $client->getResponse()->getContent());
        $filtersValueInput = $crawler->filter('input[name="geolocated_object[queryParameters][0][value]"]');
        $this->assertSame('password', $filtersValueInput->attr('type'));
        $this->assertSame('valeur enregistrée', $filtersValueInput->attr('placeholder'));

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => $this->readSubmittedParameters($crawler)]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([$importedObject], $this->fetchStoredObjects('fleet'));
    }

    public function testSavingUnchangedKeepsASecretStoredUnderAKeyWithSpacesAndTheSpacesOfAValue(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [[
                'name' => 'Truck',
                'url' => 'https://api.example.com/truck',
                'query_params' => ['apikey ' => self::STORED_SECRET, 'label' => ' abc '],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ]]],
        ]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => $this->readSubmittedParameters($crawler)]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(['apikey' => self::STORED_SECRET, 'label' => ' abc '], $this->fetchStoredObjects('fleet')[0]['query_params']);
    }

    public function testTypedSecretKeepsItsSurroundingSpaces(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT]);
        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));
        $parameters = $this->readSubmittedParameters($crawler);
        $parameters[1]['value'] = ' ' . self::TYPED_SECRET . ' ';

        $this->submitObjectForm($client, $crawler, self::SAVE_BUTTON_LABEL, ['queryParameters' => $parameters]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(['device_id' => 'truck-42', 'apikey' => ' ' . self::TYPED_SECRET . ' '], $this->fetchStoredObjects('fleet')[0]['query_params']);
    }

    public function testSimulationHidesTheHttpFieldsInTheEditPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [['name' => 'Truck', 'enable_sandbox' => true]]],
        ]);

        $crawler = $client->request('GET', $this->editObjectUrl('fleet', 'Truck'));

        $this->assertTrue($crawler->filter('[data-http-source-fields]')->getNode(0)->hasAttribute('hidden'));
    }

    public function testNewObjectPageShowsTheHttpFieldsAndTheParameterPrototype(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);

        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('Nouvel objet de la carte « fleet »', $crawler->filter('h1')->text());
        $this->assertFalse($crawler->filter('[data-http-source-fields]')->getNode(0)->hasAttribute('hidden'));
        $this->assertCount(1, $crawler->filter('template[data-query-parameter-prototype]'));
        $this->assertStringContainsString('__parameter__', $crawler->filter('template[data-query-parameter-prototype]')->html());
    }

    public function testQueryParametersLegendIsLabelledAsOptional(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);

        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        self::assertResponseIsSuccessful();
        $this->assertSame('Paramètres de requête (facultatif)', trim($crawler->filter('[data-http-source-fields] legend')->text()));
    }

    public function testSourceTypeChoicesAreGroupedUnderTheirLegend(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);

        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));

        self::assertResponseIsSuccessful();
        $sourceTypeLegend = $crawler->filter('fieldset > legend')->reduce(
            static fn (Crawler $legend): bool => 'Type de source' === trim($legend->text()),
        );
        $this->assertCount(1, $sourceTypeLegend);
        $sourceTypeFieldset = $sourceTypeLegend->ancestors()->first();
        $this->assertCount(2, $sourceTypeFieldset->filter('input[name="geolocated_object[sourceType]"]'));
        $this->assertCount(2, $crawler->filter('input[name="geolocated_object[sourceType]"]'));
        $this->assertCount(1, $sourceTypeFieldset->filter('.segmented-choice[aria-describedby="geolocated_object_sourceType_help"]'));
    }

    public function testUnknownMapAnswersNotFound(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $client->request('GET', '/admin/maps/999/objects/new');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/admin/maps/999/objects/1/edit');
        self::assertResponseStatusCodeSame(404);
    }

    public function testObjectOfAnotherMapAnswersNotFound(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITH_A_SECRET_OBJECT, ['mapName' => 'other']]);
        $truckId = $this->fetchObjectId('Truck');

        $client->request('GET', '/admin/maps/other/objects/' . $truckId . '/edit');

        self::assertResponseStatusCodeSame(404);
    }

    public function testPagesRequireAuthentication(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request('GET', '/admin/maps/fleet/objects/new');
        self::assertResponseRedirects('/admin/login');

        $client->request('GET', '/admin/maps/fleet/objects/1/edit');
        self::assertResponseRedirects('/admin/login');
    }

    public function testSubmissionWithoutCsrfTokenIsRefusedAndNothingIsStored(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::MAP_WITHOUT_OBJECT]);
        $crawler = $client->request('GET', $this->newObjectUrl('fleet'));
        $form = $crawler->selectButton(self::CREATE_BUTTON_LABEL)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['geolocated_object']['name'] = 'Truck';
        $phpValues['geolocated_object']['sourceType'] = 'sandbox';
        unset($phpValues['geolocated_object']['_token']);

        $client->request('POST', $form->getUri(), $phpValues);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
    }

    public function testAnObjectThatCannotBeDecryptedStaysListedAndItsEditPageRedirectsWithAnError(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'objects' => [['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => ['apikey' => 'secret']]]],
        ]);
        $truckId = $this->fetchObjectId('Truck');
        $this->alterStoredQueryParameters('Truck');

        $mapPageCrawler = $client->request('GET', '/admin/maps/fleet/objects');
        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('Truck', $mapPageCrawler->filter('ol[data-geolocated-object-list]')->text());

        $client->request('GET', '/admin/maps/fleet/objects/' . $truckId . '/edit');

        self::assertResponseRedirects('/admin/maps/fleet/objects', 303);
        $redirectedCrawler = $client->followRedirect();
        $this->assertStringContainsString('ne peut pas être modifié', $redirectedCrawler->filter('[role="alert"]')->text());
    }

    /**
     * @param array<string, mixed> $fieldValues
     */
    private function submitObjectForm(KernelBrowser $client, Crawler $crawler, string $buttonLabel, array $fieldValues): Crawler
    {
        $form = $crawler->selectButton($buttonLabel)->form();
        $phpValues = $form->getPhpValues();
        $phpValues['geolocated_object'] = [...$phpValues['geolocated_object'], ...$fieldValues];

        return $client->request('POST', $form->getUri(), $phpValues);
    }

    /**
     * @return list<array{key: string, value: string, storedKey: string}>
     */
    private function readSubmittedParameters(Crawler $crawler, string $buttonLabel = self::SAVE_BUTTON_LABEL): array
    {
        $phpValues = $crawler->selectButton($buttonLabel)->form()->getPhpValues();
        $submittedParameters = array_filter(
            $phpValues['geolocated_object']['queryParameters'] ?? [],
            static fn (int|string $parameterKey): bool => '__parameter__' !== $parameterKey,
            ARRAY_FILTER_USE_KEY,
        );

        return array_values($submittedParameters);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchStoredObjects(string $mapName): array
    {
        $mapConfiguration = static::getContainer()->get(DatabaseMapConfigurationSource::class)->findByMapName($mapName);
        $this->assertIsArray($mapConfiguration);

        return $mapConfiguration['objects'] ?? [];
    }

    /**
     * @return list<array{string, int}>
     */
    private function fetchStoredNamesAndPositions(): array
    {
        $rows = $this->getDatabaseConnection()->fetchAllNumeric('SELECT name, position FROM geolocated_object_definition ORDER BY position');

        return array_map(static fn (array $row): array => [(string) $row[0], (int) $row[1]], $rows);
    }

    private function newObjectUrl(string $mapName): string
    {
        return '/admin/maps/' . $mapName . '/objects/new';
    }

    private function editObjectUrl(string $mapName, string $objectName): string
    {
        return '/admin/maps/' . $mapName . '/objects/' . $this->fetchObjectId($objectName) . '/edit';
    }

    private function fetchObjectId(string $objectName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', [$objectName]);
    }
}
