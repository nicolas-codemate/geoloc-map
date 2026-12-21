<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Form\ExpiredFormMessage;
use App\Form\Model\MapSettings;
use App\Model\MapConfig;
use App\Model\NewMapStartView;
use App\Service\ConfigurationBackupRecorder;
use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\ErrorSummaryAssertionsTrait;
use App\Tests\Support\LivePropsExtractionTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationMapFormTest extends WebTestCase
{
    use AdministrationSecurityHeadersAssertionsTrait;
    use ErrorSummaryAssertionsTrait;
    use InteractsWithLiveComponents;
    use LivePropsExtractionTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const array VALID_VALUES = [
        'name' => 'new_map',
        'defaultLatitude' => '48.8575',
        'defaultLongitude' => '2.3514',
        'defaultZoomLevel' => '12',
        'refreshIntervalInSeconds' => '5',
        'lastKnownPositionMaxAgeInMinutes' => '10',
        'customMessage' => '',
    ];

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testCreatingAMapMakesItAvailableOnItsPublicAddressAndOpensItsObjects(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $this->submitCreateForm($client, []);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame('/admin/maps/new_map/objects', $client->getResponse()->headers->get('Location'));
        $crawler = $client->followRedirect();
        $this->assertStringContainsString('La carte « new_map » a été créée. Ajoutez-lui ses objets géolocalisés.', $crawler->filter('[role="status"]')->text());
        $this->assertSame('new_map', $crawler->filter('h1')->text());
        $this->assertSame('/admin/maps/new_map/objects/new', $crawler->selectLink('Ajouter un objet')->attr('href'));

        $client->request('GET', '/new_map');
        self::assertResponseIsSuccessful();
        $this->assertSame(
            [48.8575, 2.3514, 12, 5000, null],
            $this->fetchStoredSettings('new_map'),
        );
    }

    public function testCreateFormIsPrefilledWithTheDefaultZoomAndInterval(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $this->assertSame('12', $crawler->filter('#map_settings_defaultZoomLevel')->attr('value'));
        $this->assertSame('5', $crawler->filter('#map_settings_refreshIntervalInSeconds')->attr('value'));
        $this->assertSame('10', $crawler->filter('#map_settings_lastKnownPositionMaxAgeInMinutes')->attr('value'));
        $this->assertCount(0, $crawler->filter('#map_settings_renameConfirmed'));
    }

    public function testCreateFormIsPrefilledWithTheCenterShownByThePreview(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $this->assertSame(NewMapStartView::LATITUDE, (float) $crawler->filter('#map_settings_defaultLatitude')->attr('value'));
        $this->assertSame(NewMapStartView::LONGITUDE, (float) $crawler->filter('#map_settings_defaultLongitude')->attr('value'));
        $centerPicker = $crawler->filter('[data-map-center-picker]');
        $this->assertSame(NewMapStartView::LATITUDE, (float) $centerPicker->attr('data-fallback-latitude'));
        $this->assertSame(NewMapStartView::LONGITUDE, (float) $centerPicker->attr('data-fallback-longitude'));
        $this->assertSame(NewMapStartView::PICKER_FALLBACK_ZOOM_LEVEL, (int) $centerPicker->attr('data-fallback-zoom-level'));
        $this->assertFalse($crawler->filter('[data-map-center-picker]')->getNode(0)->hasAttribute('hidden'));
        $this->assertSame('Chargement de la carte…', trim($crawler->filter('[data-map-center-picker-status]')->text()));
    }

    public function testCreatingAMapWithOnlyANameKeepsThePrefilledView(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $crawler = $client->request('GET', '/admin/maps/new');

        $client->submit($crawler->selectButton('Créer la carte')->form(['map_settings[name]' => 'only_a_name']));

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([NewMapStartView::LATITUDE, NewMapStartView::LONGITUDE, 12, 5000, null], $this->fetchStoredSettings('only_a_name'));
    }

    public function testOptionalCustomMessageIsLabelledAsOptionalAndLatitudeExplainsThePaste(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $this->assertSame('Message personnalisé (facultatif)', trim($crawler->filter('label[for="map_settings_customMessage"]')->text()));
        $this->assertStringContainsString('Collez « 48.8566, 2.3522 » pour remplir aussi la longitude.', $crawler->filter('#map_settings_defaultLatitude')->ancestors()->filter('div')->first()->text());
    }

    public function testMapNameFieldIsLabelledAsTheNameOfTheMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $this->assertSame('Nom de la carte', trim($crawler->filter('label[for="map_settings_name"]')->text()));
    }

    public function testCustomMessageHelpNamesTheTwoCasesWhereItAppearsAndStaysLinkedToTheField(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $help = $crawler->filter('#map_settings_customMessage_help');
        $this->assertSame('map_settings_customMessage_help', $crawler->filter('#map_settings_customMessage')->attr('aria-describedby'));
        $this->assertSame("Ce message apparaît sur la page publique dans deux cas :", $help->filter('p')->text());
        $helpItems = $help->filter('ul > li');
        $this->assertCount(2, $helpItems);
        $this->assertSame("La carte est ouverte, mais aucun objet n'a de position : il remplace « Aucune donnée de géolocalisation ».", $helpItems->eq(0)->text());
        $this->assertSame("La carte est fermée : il s'affiche sous « Carte fermée, réouverture lundi à 8h ».", $helpItems->eq(1)->text());
    }

    public function testStartViewIsExplainedAndItsCoordinatesSitNextToThePicker(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $startView = $crawler->filter('h2:contains("Vue de départ")')->ancestors()->filter('section')->first();
        $this->assertStringContainsString("Ce que montre la carte publique à l'ouverture, et tant qu'aucun objet n'a de position (carte fermée, source indisponible). Dès qu'un objet est localisé, la carte se recadre sur lui, sans zoomer plus près que ce zoom.", $startView->text());
        $this->assertStringContainsString("Déplacez et zoomez la carte : son centre et son zoom remplissent la latitude, la longitude et le zoom.", $startView->text());
        $layout = $startView->filter('.start-view-layout');
        $this->assertCount(1, $layout);
        $this->assertCount(1, $layout->filter('[data-map-center-picker]'));
        foreach (['defaultLatitude', 'defaultLongitude', 'defaultZoomLevel'] as $fieldName) {
            $this->assertCount(1, $layout->filter('#map_settings_' . $fieldName), $fieldName);
        }
    }

    public function testEditPageOffersToDiscardTheChangesOnlyOnceThereAreSome(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        self::assertResponseIsSuccessful();
        $discardLink = $crawler->filter('.save-bar a[data-discard-changes]');
        $this->assertCount(1, $discardLink);
        $this->assertSame('Annuler les modifications', $discardLink->text());
        $this->assertSame('/admin/maps/fleet/edit', $discardLink->attr('href'));
        $this->assertTrue($discardLink->getNode(0)->hasAttribute('hidden'));
        $this->assertCount(0, $crawler->filter('.save-bar a:contains("Annuler"):not([data-discard-changes])'));
    }

    public function testRefusedEditShowsTheDiscardLinkBecauseTheChangesAreNotSaved(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $this->submitEditForm($client, 'fleet', ['defaultZoomLevel' => '99']);

        self::assertResponseStatusCodeSame(422);
        $this->assertFalse($crawler->filter('.save-bar a[data-discard-changes]')->getNode(0)->hasAttribute('hidden'));
    }

    public function testCreationKeepsACancelLinkBackToTheList(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-discard-changes]'));
        $cancelLink = $crawler->filter('.save-bar')->selectLink('Annuler');
        $this->assertCount(1, $cancelLink);
        $this->assertSame('/admin', $cancelLink->attr('href'));
    }

    public function testEditPageShowsTheEmbedSectionWithTheDefaultSizeAndTheCodeOfTheMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        self::assertResponseIsSuccessful();
        $section = $crawler->filter('[data-embed-code-settings]');
        $this->assertCount(1, $section);
        $this->assertSame('Intégration', $section->filter('h2')->text());
        $this->assertStringContainsString("Sur un site, la taille de la carte est celle du cadre (iframe) : choisissez-la, puis copiez le code.", $section->text());
        $this->assertSame('percent', $section->filter('input[name="embed-width-mode"][checked]')->attr('value'));
        $this->assertFalse($section->filter('[data-embed-width-pixels]')->getNode(0)->hasAttribute('disabled'));
        $this->assertSame('400', $section->filter('[data-embed-height]')->attr('value'));
        $embedCode = $section->filter('textarea[readonly][data-embed-code-output]');
        $this->assertSame('<iframe src="https://localhost/fleet" width="100%" height="400" style="border:0" loading="lazy" title="Carte fleet"></iframe>', $embedCode->text());
        $this->assertSame('Code d\'intégration', trim($section->filter('label[for="' . $embedCode->attr('id') . '"]')->text()));
        $this->assertSame($embedCode->attr('id'), $section->filter('button[data-copy-target]')->attr('data-copy-target'));
        $this->assertCount(0, $crawler->filter('form input[name="embed-width-mode"], form [data-embed-height]'));
    }

    public function testEditPageHeaderKeepsTheDefaultSizeInItsCopyButtonCode(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            '<iframe src="https://localhost/fleet" width="100%" height="400" style="border:0" loading="lazy" title="Carte fleet"></iframe>',
            $crawler->filter('[data-embed-code-field] input')->attr('value'),
        );
    }

    public function testCreationShowsNoEmbedSection(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[data-embed-code-settings]'));
    }

    public function testLastKnownPositionDurationInMinutesIsStoredInSecondsAndShownInMinutesOnTheEditPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $this->submitCreateForm($client, ['lastKnownPositionMaxAgeInMinutes' => '15']);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(900, $this->fetchStoredLastKnownPositionMaxAge('new_map'));
        $crawler = $client->request('GET', '/admin/maps/new_map/edit');
        $this->assertSame('15', $crawler->filter('#map_settings_lastKnownPositionMaxAgeInMinutes')->attr('value'));
    }

    public function testEditingTheLastKnownPositionDurationKeepsTheOtherSettings(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'refresh_interval' => 7000, 'last_known_position_max_age' => 1200],
        ]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $this->assertSame('20', $crawler->filter('#map_settings_lastKnownPositionMaxAgeInMinutes')->attr('value'));

        $this->submitEditForm($client, 'fleet', ['lastKnownPositionMaxAgeInMinutes' => '0']);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(0, $this->fetchStoredLastKnownPositionMaxAge('fleet'));
        $this->assertSame(7000, $this->fetchStoredSettings('fleet')[3]);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function refusedValuesProvider(): iterable
    {
        yield 'latitude below -90' => [['defaultLatitude' => '-90.5'], 'defaultLatitude', 'La latitude doit être comprise entre -90 et 90.'];
        yield 'latitude above 90' => [['defaultLatitude' => '90.5'], 'defaultLatitude', 'La latitude doit être comprise entre -90 et 90.'];
        yield 'latitude not a number' => [['defaultLatitude' => 'abc'], 'defaultLatitude', 'La latitude doit être un nombre.'];
        yield 'latitude empty' => [['defaultLatitude' => ''], 'defaultLatitude', 'La latitude est obligatoire.'];
        yield 'longitude below -180' => [['defaultLongitude' => '-180.5'], 'defaultLongitude', 'La longitude doit être comprise entre -180 et 180.'];
        yield 'longitude above 180' => [['defaultLongitude' => '180.5'], 'defaultLongitude', 'La longitude doit être comprise entre -180 et 180.'];
        yield 'longitude not a number' => [['defaultLongitude' => 'abc'], 'defaultLongitude', 'La longitude doit être un nombre.'];
        yield 'zoom below 0' => [['defaultZoomLevel' => '-1'], 'defaultZoomLevel', 'Le niveau de zoom doit être compris entre 0 et 19.'];
        yield 'zoom above 19' => [['defaultZoomLevel' => '20'], 'defaultZoomLevel', 'Le niveau de zoom doit être compris entre 0 et 19.'];
        yield 'zoom not an integer' => [['defaultZoomLevel' => '1.5'], 'defaultZoomLevel', 'Le niveau de zoom doit être un nombre entier.'];
        yield 'interval 0 seconds' => [['refreshIntervalInSeconds' => '0'], 'refreshIntervalInSeconds', "L'intervalle de rafraîchissement doit être compris entre 1 et 86400 secondes."];
        yield 'interval above one day' => [['refreshIntervalInSeconds' => '86401'], 'refreshIntervalInSeconds', "L'intervalle de rafraîchissement doit être compris entre 1 et 86400 secondes."];
        yield 'interval overflowing milliseconds' => [['refreshIntervalInSeconds' => '9223372036854775807'], 'refreshIntervalInSeconds', "L'intervalle de rafraîchissement doit être compris entre 1 et 86400 secondes."];
        yield 'interval not an integer' => [['refreshIntervalInSeconds' => '2.5'], 'refreshIntervalInSeconds', "L'intervalle de rafraîchissement doit être un nombre entier de secondes."];
        yield 'last known position duration below 0' => [['lastKnownPositionMaxAgeInMinutes' => '-1'], 'lastKnownPositionMaxAgeInMinutes', "La durée d'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes."];
        yield 'last known position duration above 7 days' => [['lastKnownPositionMaxAgeInMinutes' => '10081'], 'lastKnownPositionMaxAgeInMinutes', "La durée d'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes."];
        yield 'last known position duration overflowing seconds' => [['lastKnownPositionMaxAgeInMinutes' => '9223372036854775807'], 'lastKnownPositionMaxAgeInMinutes', "La durée d'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes."];
        yield 'last known position duration not an integer' => [['lastKnownPositionMaxAgeInMinutes' => '1.5'], 'lastKnownPositionMaxAgeInMinutes', "La durée d'affichage de la dernière position connue doit être un nombre entier de minutes."];
        yield 'last known position duration not a number' => [['lastKnownPositionMaxAgeInMinutes' => 'abc'], 'lastKnownPositionMaxAgeInMinutes', "La durée d'affichage de la dernière position connue doit être un nombre entier de minutes."];
        yield 'message above 500 characters' => [['customMessage' => str_repeat('a', 501)], 'customMessage', 'Le message ne peut pas dépasser 500 caractères.'];
        yield 'name empty' => [['name' => ''], 'name', 'Le nom de la carte est obligatoire.'];
        yield 'name above 255 characters' => [['name' => str_repeat('a', 256)], 'name', 'Le nom ne peut pas dépasser 255 caractères.'];
        yield 'name with a dot' => [['name' => 'a.b'], 'name', 'Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ».'];
        yield 'name with a space' => [['name' => 'a b'], 'name', 'Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ».'];
        yield 'name admin' => [['name' => 'admin'], 'name', 'Ce nom est réservé : choisissez-en un autre.'];
        yield 'name Admin' => [['name' => 'Admin'], 'name', 'Ce nom est réservé : choisissez-en un autre.'];
        yield 'name starting with underscore' => [['name' => '_wdt'], 'name', 'Ce nom est réservé : choisissez-en un autre.'];
    }

    /**
     * @param array<string, string> $overriddenValues
     */
    #[DataProvider('refusedValuesProvider')]
    public function testRefusedValueShowsAFrenchErrorOnItsFieldAndStoresNothing(array $overriddenValues, string $fieldName, string $expectedMessage): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $this->submitCreateForm($client, $overriddenValues);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame([$expectedMessage], $this->collectFieldErrors($crawler, $fieldName));
        $this->assertSame(0, $this->countRows('map_definition'));
        $this->assertFieldIsMarkedInvalidAndLinkedToItsErrors($crawler, '#map_settings_' . $fieldName);
        $this->assertErrorSummaryIsFocusedAndLinksToExistingElements($crawler, 'Non enregistré', 1);
        $this->assertSame('#map_settings_' . $fieldName, $crawler->filter('[data-form-error-summary] a')->attr('href'));
        $this->assertFalse($crawler->filter('[data-unsaved-changes]')->getNode(0)->hasAttribute('hidden'));
    }

    public function testCreateFormShowsNoInvalidFieldAndHidesTheUnsavedChangesMention(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[aria-invalid]'));
        $this->assertNoErrorSummary($crawler);
        $this->assertTrue($crawler->filter('[data-unsaved-changes]')->getNode(0)->hasAttribute('hidden'));
        $this->assertTrue($crawler->filter('.save-bar [data-submission-failure]')->getNode(0)->hasAttribute('hidden'));
        $this->assertSame('', trim($crawler->filter('.save-bar [data-submission-failure-message]')->text()));
        $this->assertSame('Réessayer', trim($crawler->filter('.save-bar [data-submission-retry]')->text()));
    }

    /**
     * @return iterable<string, array{array<string, string>, array{float, float, int, int, string|null}}>
     */
    public static function acceptedLimitsProvider(): iterable
    {
        yield 'lowest values' => [
            ['defaultLatitude' => '-90', 'defaultLongitude' => '-180', 'defaultZoomLevel' => '0', 'refreshIntervalInSeconds' => '1'],
            [-90.0, -180.0, 0, 1000, null],
        ];
        yield 'highest values' => [
            ['defaultLatitude' => '90', 'defaultLongitude' => '180', 'defaultZoomLevel' => '19', 'refreshIntervalInSeconds' => '86400', 'customMessage' => str_repeat('a', 500)],
            [90.0, 180.0, 19, 86_400_000, str_repeat('a', 500)],
        ];
    }

    /**
     * @param array<string, string>                          $overriddenValues
     * @param array{float, float, int, int, string|null} $expectedStoredSettings
     */
    #[DataProvider('acceptedLimitsProvider')]
    public function testAcceptedLimitsAreStored(array $overriddenValues, array $expectedStoredSettings): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $this->submitCreateForm($client, $overriddenValues);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame($expectedStoredSettings, $this->fetchStoredSettings('new_map'));
    }

    public function testNameOf255CharactersIsAccepted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $this->submitCreateForm($client, ['name' => str_repeat('a', 255)]);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(1, $this->countRows('map_definition'));
    }

    public function testDuplicateNameIsRefusedWhateverItsCase(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        foreach (['fleet', 'Fleet'] as $duplicateName) {
            $crawler = $this->submitCreateForm($client, ['name' => $duplicateName]);

            self::assertResponseStatusCodeSame(422);
            $this->assertSame(['Une carte porte déjà ce nom.'], $this->collectFieldErrors($crawler, 'name'));
        }
        $this->assertSame(1, $this->countRows('map_definition'));
    }

    public function testEmptyCustomMessageIsStoredAsNullAndThePublicPageShowsTheDefaultMessage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $this->submitCreateForm($client, ['customMessage' => "  \n "]);

        self::assertResponseStatusCodeSame(303);
        $this->assertNull($this->getDatabaseConnection()->fetchOne('SELECT custom_message FROM map_definition WHERE name = ?', ['new_map']));
        $crawler = $client->request('GET', '/new_map');
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $this->extractLiveProps($crawler)['customMessage']);
    }

    public function testHtmlInCustomMessageIsEscapedInTheFormAndOnThePublicPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $htmlMessage = '<script>alert(1)</script>';

        $this->submitCreateForm($client, ['customMessage' => $htmlMessage]);
        self::assertResponseStatusCodeSame(303);

        $editCrawler = $client->request('GET', '/admin/maps/new_map/edit');
        self::assertResponseIsSuccessful();
        $this->assertStringNotContainsString($htmlMessage, (string) $client->getResponse()->getContent());
        $this->assertSame($htmlMessage, $editCrawler->filter('#map_settings_customMessage')->text());

        $publicCrawler = $client->request('GET', '/new_map');
        self::assertResponseIsSuccessful();
        $this->assertStringNotContainsString($htmlMessage, (string) $client->getResponse()->getContent());
        $this->assertSame($htmlMessage, $this->extractLiveProps($publicCrawler)['customMessage']);
    }

    public function testSubmissionWithoutTheSessionCsrfTokenIsRefused(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $crawler = $client->request('GET', '/admin/maps/new');
        $form = $crawler->selectButton('Créer la carte')->form();
        $form['map_settings[name]'] = 'new_map';
        $form['map_settings[defaultLatitude]'] = '1';
        $form['map_settings[defaultLongitude]'] = '1';

        $crawler = $client->submit($form, ['map_settings[_token]' => 'forged']);

        self::assertResponseStatusCodeSame(422);
        $this->assertStringContainsString(ExpiredFormMessage::TEXT, $crawler->filter('main')->text());
        $this->assertSame(0, $this->countRows('map_definition'));
    }

    public function testCreateFormCarriesAHiddenSessionToken(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/new');

        $token = $crawler->filter('input[type="hidden"][name="map_settings[_token]"]');
        $this->assertCount(1, $token);
        $this->assertGreaterThan(20, strlen((string) $token->attr('value')));
        $this->assertCount(0, $crawler->filter('main form[data-controller~="csrf-protection"], main form[data-turbo="false"]'));
    }

    public function testEditShowsTheStoredSettingsAndSavesTheChanges(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'default_latitude' => 10.5,
                'default_longitude' => 20.5,
                'default_zoom_level' => 8,
                'refresh_interval' => 7000,
                'custom_message' => 'Hors service',
            ],
        ]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        self::assertResponseIsSuccessful();
        $this->assertSame('fleet', $crawler->filter('#map_settings_name')->attr('value'));
        $this->assertSame('7', $crawler->filter('#map_settings_refreshIntervalInSeconds')->attr('value'));
        $this->assertCount(0, $crawler->filter('main p:contains("Valeur enregistrée")'));

        $this->submitEditForm($client, 'fleet', ['name' => 'fleet', 'refreshIntervalInSeconds' => '9', 'customMessage' => 'Retour demain']);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([10.5, 20.5, 8, 9000, 'Retour demain'], $this->fetchStoredSettings('fleet'));
        $listCrawler = $client->followRedirect();
        $this->assertStringContainsString('La carte « fleet » a été modifiée.', $listCrawler->filter('[role="status"]')->text());
    }

    public function testEditShowsAndSavesTheCoordinatesWithoutLoss(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'default_latitude' => 48.857512, 'default_longitude' => 2.351423],
        ]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        self::assertResponseIsSuccessful();
        $this->assertSame(48.857512, (float) $crawler->filter('#map_settings_defaultLatitude')->attr('value'));
        $this->assertSame(2.351423, (float) $crawler->filter('#map_settings_defaultLongitude')->attr('value'));

        $configurationBackupRecorder = static::getContainer()->get(ConfigurationBackupRecorder::class);
        $this->assertInstanceOf(ConfigurationBackupRecorder::class, $configurationBackupRecorder);
        $configurationBackupRecorder->record(ConfigurationBackupReason::Modification);
        $backupFileNamesBeforeSave = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNamesBeforeSave);

        $this->submitEditForm($client, 'fleet', []);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([48.857512, 2.351423], array_slice($this->fetchStoredSettings('fleet'), 0, 2));
        $this->assertSame($backupFileNamesBeforeSave, $this->findBackupFileNames());
    }

    public function testSavingMapsImportedWithMoreThanSevenDecimalsWritesNoBackup(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'fleet', 'default_latitude' => 48.123456789, 'default_longitude' => 2.987654321],
        ]);
        $configurationBackupRecorder = static::getContainer()->get(ConfigurationBackupRecorder::class);
        $this->assertInstanceOf(ConfigurationBackupRecorder::class, $configurationBackupRecorder);
        $configurationBackupRecorder->record(ConfigurationBackupReason::Modification);
        $backupFileNamesBeforeSave = $this->findBackupFileNames();
        $this->assertCount(1, $backupFileNamesBeforeSave);

        $this->submitEditForm($client, 'fleet', []);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame([48.1234568, 2.9876543], array_slice($this->fetchStoredSettings('fleet'), 0, 2));
        $this->assertSame($backupFileNamesBeforeSave, $this->findBackupFileNames());
    }

    public function testStoredIntervalThatIsNotAWholeNumberOfSecondsIsShownRoundedUpWithAHelpText(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet', 'refresh_interval' => 1500]]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        self::assertResponseIsSuccessful();
        $this->assertSame('2', $crawler->filter('#map_settings_refreshIntervalInSeconds')->attr('value'));
        $this->assertStringContainsString(
            'Valeur enregistrée : 1500 ms, affichée arrondie à 2 s. Elle sera enregistrée à 2 s si vous validez.',
            $crawler->filter('main')->text(),
        );
        $this->assertSame(1500, (int) $this->getDatabaseConnection()->fetchOne('SELECT refresh_interval FROM map_definition'));

        $this->submitEditForm($client, 'fleet', []);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(2000, (int) $this->getDatabaseConnection()->fetchOne('SELECT refresh_interval FROM map_definition'));
    }

    public function testStoredMaxAgeThatIsNotAWholeNumberOfMinutesIsShownRoundedUpWithAHelpText(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet', 'last_known_position_max_age' => 90]]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        self::assertResponseIsSuccessful();
        $this->assertSame('2', $crawler->filter('#map_settings_lastKnownPositionMaxAgeInMinutes')->attr('value'));
        $this->assertStringContainsString(
            "Valeur enregistrée\u{202F}: 90 s, affichée arrondie à 2 min. Elle sera enregistrée à 2 min si vous validez.",
            $crawler->filter('main')->text(),
        );

        $this->submitEditForm($client, 'fleet', []);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(120, (int) $this->getDatabaseConnection()->fetchOne('SELECT last_known_position_max_age FROM map_definition'));
    }

    public function testEditPageShowsTheRenameWarningWithThePublicAddress(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        self::assertResponseIsSuccessful();
        $expectedWarning = MapSettings::describeRenameWarning('fleet');
        $this->assertStringContainsString($expectedWarning, $crawler->filter('main')->text());
    }

    public function testRenameWithoutConfirmationIsRefusedAndKeepsTheName(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $this->submitEditForm($client, 'fleet', ['name' => 'renamed']);

        self::assertResponseStatusCodeSame(422);
        $renameErrors = $this->collectFieldErrors($crawler, 'renameConfirmed');
        $this->assertCount(1, $renameErrors);
        $this->assertStringContainsString('/fleet ne répondra plus', $renameErrors[0]);
        $this->assertSame(1, (int) $this->getDatabaseConnection()->fetchOne("SELECT COUNT(*) FROM map_definition WHERE name = 'fleet'"));
    }

    public function testRenameWithConfirmationMovesThePublicAddress(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $this->submitEditForm($client, 'fleet', ['name' => 'renamed'], confirmRename: true);

        self::assertResponseStatusCodeSame(303);
        $client->request('GET', '/fleet');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/renamed');
        self::assertResponseIsSuccessful();
    }

    public function testRenameToAnotherMapNameIsRefusedEvenWhenConfirmed(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet'], ['mapName' => 'trucks']]);

        $crawler = $this->submitEditForm($client, 'fleet', ['name' => 'TRUCKS'], confirmRename: true);

        self::assertResponseStatusCodeSame(422);
        $this->assertSame(['Une carte porte déjà ce nom.'], $this->collectFieldErrors($crawler, 'name'));
    }

    public function testCaseOnlyChangeOfTheOwnNameIsNotAUniquenessConflict(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $this->submitEditForm($client, 'fleet', ['name' => 'Fleet'], confirmRename: true);

        self::assertResponseStatusCodeSame(303);
    }

    public function testAnOpenPageSeesTheMessageEditedThroughTheForm(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'custom_message' => 'Message A',
                'time_ranges' => [
                    ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], 'startTime' => 'closed'],
                ],
            ],
        ]);
        $visitorClient = new KernelBrowser($client->getKernel());
        $openPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient);
        $this->assertSame('Message A', $openPage->call('refreshMap')->component()->customMessage);

        $this->submitEditForm($client, 'fleet', ['customMessage' => 'Message B']);
        self::assertResponseStatusCodeSame(303);

        $refreshedComponent = $openPage->call('refreshMap')->component();
        $this->assertSame('Message B', $refreshedComponent->customMessage);
    }

    public function testEditKeepsAMapWhoseObjectsCannotBeDecrypted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'objects' => [['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => ['api_key' => 'secret']]],
            ],
        ]);
        $this->alterStoredQueryParameters('Truck');

        $client->request('GET', '/admin/maps/fleet/edit');
        self::assertResponseIsSuccessful();
        $this->submitEditForm($client, 'fleet', ['customMessage' => 'Message modifié']);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(1, $this->countRows('geolocated_object_definition'));
        $this->assertSame('Message modifié', $this->fetchStoredSettings('fleet')[4]);
    }

    public function testRenameMovesTheAdministrationAddress(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $this->submitEditForm($client, 'fleet', ['name' => 'fleet2'], confirmRename: true);

        self::assertResponseRedirects('/admin/maps/fleet2/edit', 303);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        self::assertResponseStatusCodeSame(404);
        $this->assertSame('Carte introuvable', $crawler->filter('h1')->text());
        $this->assertSame('/admin', $crawler->selectLink('Voir la liste des cartes')->attr('href'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unknownMapNameProvider(): iterable
    {
        yield 'an id, as in an address saved before the map names' => ['999', '/admin/maps/999/edit'];
        yield 'the name with another case' => ['Fleet', '/admin/maps/Fleet/edit'];
        yield 'a name no map carries' => ['trucks', '/admin/maps/trucks/edit'];
    }

    #[DataProvider('unknownMapNameProvider')]
    public function testEditOfAnUnknownMapShowsTheUnknownMapPage(string $unknownMapName, string $editAddress): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', $editAddress);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHasAdministrationSecurityHeaders($client);
        $this->assertSame('Carte introuvable', $crawler->filter('h1')->text());
        $this->assertStringContainsString('Aucune carte ne porte ce nom.', $crawler->filter('main')->text());
        $this->assertStringNotContainsString($unknownMapName, $crawler->filter('main')->text());
        $this->assertSame('/admin', $crawler->selectLink('Voir la liste des cartes')->attr('href'));
    }

    public function testAMapNamedNewOpensAtItsEditAddress(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'new']]);

        $crawler = $client->request('GET', '/admin/maps/new/edit');

        self::assertResponseIsSuccessful();
        $this->assertSame('new', $crawler->filter('h1')->text());
    }

    public function testFormPagesRequireAuthentication(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request('GET', '/admin/maps/new');
        self::assertResponseRedirects('/admin/login');

        $client->request('GET', '/admin/maps/fleet/edit');
        self::assertResponseRedirects('/admin/login');
    }

    public function testListLinksToTheFormPages(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $crawler = $client->request('GET', '/admin');

        $this->assertSame('/admin/maps/new', $crawler->selectLink('Créer une carte')->attr('href'));
        $this->assertSame('/admin/maps/fleet/edit', $crawler->filter('tbody a[href$="/edit"]')->attr('href'));
    }

    public function testEmptyListLinksToTheCreationOfTheFirstMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin');

        $this->assertSame('/admin/maps/new', $crawler->selectLink('Créer la première carte')->attr('href'));
    }

    /**
     * @param array<string, string> $overriddenValues
     */
    private function submitCreateForm(KernelBrowser $client, array $overriddenValues): Crawler
    {
        $crawler = $client->request('GET', '/admin/maps/new');
        self::assertResponseIsSuccessful();

        return $client->submit($crawler->selectButton('Créer la carte')->form(), $this->prefixFieldNames([...self::VALID_VALUES, ...$overriddenValues]));
    }

    /**
     * @param array<string, string> $overriddenValues
     */
    private function submitEditForm(KernelBrowser $client, string $mapName, array $overriddenValues, bool $confirmRename = false): Crawler
    {
        $crawler = $client->request('GET', '/admin/maps/' . $mapName . '/edit');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Enregistrer')->form($this->prefixFieldNames($overriddenValues));
        if ($confirmRename) {
            $form['map_settings[renameConfirmed]']->tick();
        }

        return $client->submit($form);
    }

    /**
     * @param array<string, string> $values
     *
     * @return array<string, string>
     */
    private function prefixFieldNames(array $values): array
    {
        $prefixedValues = [];
        foreach ($values as $fieldName => $value) {
            $prefixedValues['map_settings[' . $fieldName . ']'] = $value;
        }

        return $prefixedValues;
    }

    private function assertFieldIsMarkedInvalidAndLinkedToItsErrors(Crawler $crawler, string $fieldSelector): void
    {
        $field = $crawler->filter($fieldSelector);
        $this->assertSame('true', $field->attr('aria-invalid'));

        $describedByIds = explode(' ', (string) $field->attr('aria-describedby'));
        $this->assertNotSame([''], $describedByIds);
        foreach ($describedByIds as $describedById) {
            $this->assertCount(1, $crawler->filter('#' . $describedById), 'No element has the id ' . $describedById);
        }
    }

    /**
     * @return list<string>
     */
    private function collectFieldErrors(Crawler $crawler, string $fieldName): array
    {
        $fieldRow = $crawler->filter('#map_settings_' . $fieldName)->ancestors()->filter('div')->first();
        $errorMessages = $fieldRow->filter('ul:not([class]) > li')->each(static fn (Crawler $item): string => trim($item->text()));

        return array_values($errorMessages);
    }

    /**
     * @return array{float, float, int, int, string|null}
     */
    private function fetchStoredSettings(string $mapName): array
    {
        $row = $this->getDatabaseConnection()->fetchAssociative(
            'SELECT default_latitude, default_longitude, default_zoom_level, refresh_interval, custom_message FROM map_definition WHERE name = ?',
            [$mapName],
        );
        $this->assertIsArray($row);

        return [
            (float) $row['default_latitude'],
            (float) $row['default_longitude'],
            (int) $row['default_zoom_level'],
            (int) $row['refresh_interval'],
            $row['custom_message'],
        ];
    }

    private function fetchStoredLastKnownPositionMaxAge(string $mapName): int
    {
        return (int) $this->getDatabaseConnection()->fetchOne('SELECT last_known_position_max_age FROM map_definition WHERE name = ?', [$mapName]);
    }
}
