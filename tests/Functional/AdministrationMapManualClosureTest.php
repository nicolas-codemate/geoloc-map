<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Form\ExpiredFormMessage;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\PublicMapPageAfterManualClosureTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

class AdministrationMapManualClosureTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use LoggedInAdministrationClientTrait;
    use PublicMapPageAfterManualClosureTrait;
    use TemporarySqliteDatabaseTrait;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mapSheetTabProvider(): iterable
    {
        yield 'settings' => ['/edit', 'settings'];
        yield 'geolocated objects' => ['/objects', 'geolocated_objects'];
        yield 'time rules' => ['/time-rules', 'time_rules'];
    }

    #[DataProvider('mapSheetTabProvider')]
    public function testEachTabOffersToCloseAnOpenMapAndToReopenAClosedOne(string $tabPath, string $tabKey): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $this->mockFridayAtNoon();

        $crawler = $client->request('GET', '/admin/maps/fleet' . $tabPath);

        $closeLink = $crawler->filter('.map-sheet-heading a[data-confirmation-dialog="close-map-dialog"]');
        $this->assertSame('Fermer la carte fleet', $closeLink->text());
        $this->assertSame('/admin/maps/fleet/close?returnTab=' . $tabKey, $closeLink->attr('href'));
        $this->assertCount(0, $crawler->filter('.map-sheet-heading a[data-confirmation-dialog="reopen-map-dialog"]'));

        $client->submit($crawler->filter('dialog#close-map-dialog')->selectButton('Fermer la carte')->form());

        self::assertResponseRedirects('/admin/maps/fleet' . $tabPath);
        $crawler = $client->followRedirect();
        $this->assertSame(['La carte « fleet » est fermée jusqu\'à réouverture.'], $this->readFlashMessages($crawler, 'status'));
        $reopenLink = $crawler->filter('.map-sheet-heading a[data-confirmation-dialog="reopen-map-dialog"]');
        $this->assertSame('Rouvrir la carte fleet', $reopenLink->text());
        $this->assertSame('/admin/maps/fleet/reopen?returnTab=' . $tabKey, $reopenLink->attr('href'));
        $this->assertCount(0, $crawler->filter('.map-sheet-heading a[data-confirmation-dialog="close-map-dialog"]'));

        $client->submit($crawler->filter('dialog#reopen-map-dialog')->selectButton('Rouvrir la carte')->form());

        self::assertResponseRedirects('/admin/maps/fleet' . $tabPath);
        $crawler = $client->followRedirect();
        $this->assertSame(['La carte « fleet » est rouverte : elle suit de nouveau ses règles horaires.'], $this->readFlashMessages($crawler, 'status'));
        $this->assertCount(1, $crawler->filter('.map-sheet-heading a[data-confirmation-dialog="close-map-dialog"]'));
    }

    public function testTheHeaderOfAMapWithoutPublicAddressStillOffersToClose(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        $this->assertCount(1, $crawler->filter('.map-sheet-heading .button-row a[data-confirmation-dialog="close-map-dialog"]'));
    }

    public function testClosurePageShowsTheFormAndClosesNothingOnGet(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();

        $crawler = $client->request('GET', '/admin/maps/fleet/close?returnTab=time_rules');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Fermer la carte « fleet » ?');
        $this->assertSame(
            'La page publique affiche « Carte fermée » et ne montre plus les objets géolocalisés, quelles que soient les règles horaires. Les pages déjà ouvertes suivent à leur prochain rafraîchissement.',
            $crawler->filter('main section p')->eq(0)->text(),
        );
        $this->assertSame('Réouverture automatique (facultatif)', $crawler->filter('fieldset legend')->text());
        $this->assertSame('15/12/2026', $crawler->filter('input[name="reopensOnDate"]')->attr('placeholder'));
        $this->assertSame('8h30', $crawler->filter('input[name="reopensAtTime"]')->attr('placeholder'));
        $this->assertSame(
            "Laissez vide pour garder la carte fermée jusqu'à « Rouvrir la carte ». Une heure seule vaut pour aujourd'hui.",
            $crawler->filter('fieldset .help-text')->text(),
        );
        $this->assertSame('Fermer la carte', $crawler->filter('form button.danger')->text());
        $this->assertSame('/admin/maps/fleet/time-rules', $crawler->selectLink('Annuler')->attr('href'));
        $this->assertSame('/admin/maps/fleet/close?returnTab=time_rules', $crawler->filter('main form')->attr('action'));
        $this->assertNull($this->readStoredClosure('fleet'));
    }

    public function testClosureDialogHoldsTheSameContentAsThePage(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        $dialog = $crawler->filter('dialog#close-map-dialog');
        $this->assertSame('close-map-dialog-title', $dialog->attr('aria-labelledby'));
        $this->assertSame('Fermer la carte « fleet » ?', $dialog->filter('h2')->text());
        $this->assertStringStartsWith('La page publique affiche « Carte fermée »', $dialog->filter('p')->eq(0)->text());
        $this->assertSame('Réouverture automatique (facultatif)', $dialog->filter('fieldset legend')->text());
        $this->assertCount(1, $dialog->filter('input[name="reopensOnDate"]'));
        $this->assertCount(1, $dialog->filter('input[name="reopensAtTime"]'));
        $firstControl = $dialog->filter('.button-row.align-end')->children('a, button, form')->first();
        $this->assertSame('Annuler', $firstControl->text());
        $this->assertTrue($firstControl->matches('button[autofocus][data-confirmation-dialog-close]'));
        $this->assertSame('/admin/maps/fleet/close?returnTab=settings', $dialog->filter('form')->attr('action'));
    }

    public function testReopeningPageAndDialogHoldTheSameContent(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);

        $pageCrawler = $client->request('GET', '/admin/maps/fleet/reopen?returnTab=geolocated_objects');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Rouvrir la carte « fleet » ?');
        $this->assertSame('La carte suit de nouveau ses règles horaires dès maintenant.', $pageCrawler->filter('main section p')->text());
        $this->assertSame('Rouvrir la carte', $pageCrawler->filter('form button.primary')->text());
        $this->assertCount(0, $pageCrawler->filter('form button.danger'));
        $this->assertSame('/admin/maps/fleet/objects', $pageCrawler->selectLink('Annuler')->attr('href'));
        $this->assertSame('/admin/maps/fleet/reopen?returnTab=geolocated_objects', $pageCrawler->filter('main form')->attr('action'));
        $this->assertNotNull($this->readStoredClosure('fleet'));

        $dialog = $client->request('GET', '/admin/maps/fleet/objects')->filter('dialog#reopen-map-dialog');
        $this->assertSame('Rouvrir la carte « fleet » ?', $dialog->filter('h2')->text());
        $this->assertSame('La carte suit de nouveau ses règles horaires dès maintenant.', $dialog->filter('p')->text());
        $this->assertTrue($dialog->filter('.button-row.align-end')->children('a, button, form')->first()->matches('button[autofocus][data-confirmation-dialog-close]'));
        $this->assertSame('primary', $dialog->filter('form button[type="submit"]')->attr('class'));
    }

    public function testClosingWithoutAnEndShowsTheMapClosedEverywhere(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $this->mockFridayAtNoon();

        $client->request('GET', '/admin/maps/fleet/close?returnTab=geolocated_objects');
        $crawler = $client->submitForm('Fermer la carte');

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/maps/fleet/objects');
        $this->assertNotNull($this->readStoredClosure('fleet'));
        $this->assertNull($this->readStoredClosure('fleet')['reopensAt']);

        $listCrawler = $client->request('GET', '/admin');
        $this->assertSame('Fermée manuellement', $listCrawler->filter('tbody tr .schedule-state')->text());
        $this->assertSame('Carte fermée', $this->openPublicPage($client)->closingNotice);
        $this->assertFalse($this->openPublicPage($client)->hasMarkers);
    }

    public function testClosingWithADateAndATimeStoresTheEndAndNamesItInTheFlash(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $this->mockFridayAtNoon();

        $client->request('GET', '/admin/maps/fleet/close');
        $client->submitForm('Fermer la carte', ['reopensOnDate' => '17/06/2025', 'reopensAtTime' => '8h30']);

        self::assertResponseRedirects('/admin/maps/fleet/edit');
        $crawler = $client->followRedirect();
        $this->assertSame(["La carte « fleet » est fermée jusqu'au mardi à 8h30."], $this->readFlashMessages($crawler, 'status'));
        $storedClosure = $this->readStoredClosure('fleet');
        $this->assertSame('2025-06-17 06:30:00', $storedClosure['reopensAt']);
        $this->assertSame('2025-06-13 10:00:00', $storedClosure['startedAt']);
        $this->assertSame('Carte fermée, réouverture mardi à 8h30', $this->openPublicPage($client)->closingNotice);
    }

    public function testClosingWithATimeAloneEndsToday(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $this->mockFridayAtNoon();

        $client->request('GET', '/admin/maps/fleet/close');
        $client->submitForm('Fermer la carte', ['reopensOnDate' => '', 'reopensAtTime' => '15h']);

        self::assertResponseRedirects('/admin/maps/fleet/edit');
        $crawler = $client->followRedirect();
        $this->assertSame(["La carte « fleet » est fermée jusqu'à 15h aujourd'hui."], $this->readFlashMessages($crawler, 'status'));
        $this->assertSame('2025-06-13 13:00:00', $this->readStoredClosure('fleet')['reopensAt']);
    }

    public function testAnEndInTheRepeatedOctoberHourReopensAtItsFirstPassLikeATimeRule(): void
    {
        $fleetMapConfiguration = $this->buildFleetMapConfiguration();
        $fleetMapConfiguration['time_ranges'] = [['days' => ['Sunday'], 'startTime' => '02:30', 'endTime' => '23:00']];
        $client = $this->createLoggedInAdministrationClientWithMaps([$fleetMapConfiguration]);
        static::mockTime(new DateTimeImmutable('2026-10-24 12:00:00', new DateTimeZone('Europe/Paris')));

        $client->request('GET', '/admin/maps/fleet/close');
        $client->submitForm('Fermer la carte', ['reopensOnDate' => '25/10/2026', 'reopensAtTime' => '2h30']);

        self::assertResponseRedirects('/admin/maps/fleet/edit');
        $this->assertSame('2026-10-25 00:30:00', $this->readStoredClosure('fleet')['reopensAt']);

        static::mockTime(new DateTimeImmutable('2026-10-25T00:30:00+00:00'));
        $publicPage = $this->openPublicPage($client);
        $this->assertNull($publicPage->closingNotice);
        $this->assertTrue($publicPage->hasMarkers);
    }

    public function testClosingAgainOverwritesTheClosureInPlace(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), new DateTimeImmutable('2025-06-20 08:00:00', new DateTimeZone('Europe/Paris')));

        $client->request('GET', '/admin/maps/fleet/close');
        $client->submitForm('Fermer la carte');

        $this->assertNull($this->readStoredClosure('fleet')['reopensAt']);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function refusedEndProvider(): iterable
    {
        yield 'unreadable date' => ['demain', '8h', 'Saisissez une date comme 15/12/2026.', 'close-map-reopens-on-date'];
        yield 'date that does not exist' => ['31/02/2027', '8h', "Le 31/02/2027 n'existe pas.", 'close-map-reopens-on-date'];
        yield 'unreadable time' => ['17/06/2025', 'matin', 'Saisissez une heure comme 8h, 8h30 ou 08:30.', 'close-map-reopens-at-time'];
        yield 'date without time' => ['17/06/2025', '', "Saisissez aussi l'heure de réouverture.", 'close-map-reopens-at-time'];
        yield 'end in the past' => ['12/06/2025', '8h', 'Choisissez une réouverture à venir.', 'close-map-reopens-on-date'];
        yield 'time already passed today' => ['', '9h', 'Choisissez une réouverture à venir.', 'close-map-reopens-at-time'];
    }

    #[DataProvider('refusedEndProvider')]
    public function testARefusedEndAnswers422WithItsMessageUnderTheFieldAndStoresNothing(string $typedDate, string $typedTime, string $expectedMessage, string $expectedFieldId): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $this->mockFridayAtNoon();

        $client->request('GET', '/admin/maps/fleet/close?returnTab=time_rules');
        $crawler = $client->submitForm('Fermer la carte', ['reopensOnDate' => $typedDate, 'reopensAtTime' => $typedTime]);

        self::assertResponseStatusCodeSame(422);
        $this->assertNull($this->readStoredClosure('fleet'));
        $refusal = $crawler->filter('main ul');
        $this->assertCount(1, $refusal);
        $this->assertSame($expectedMessage, $refusal->text());
        $this->assertSame($expectedFieldId . '-error', $refusal->attr('id'));
        $refusedField = $crawler->filter('#' . $expectedFieldId);
        $this->assertSame('true', $refusedField->attr('aria-invalid'));
        $this->assertStringContainsString($expectedFieldId . '-error', (string) $refusedField->attr('aria-describedby'));
        $this->assertSame($typedDate, $crawler->filter('input[name="reopensOnDate"]')->attr('value'));
        $this->assertSame($typedTime, $crawler->filter('input[name="reopensAtTime"]')->attr('value'));
        $this->assertSame('/admin/maps/fleet/close?returnTab=time_rules', $crawler->filter('main form')->attr('action'));
        $this->assertTrue($this->openPublicPage($client)->hasMarkers);
    }

    public function testClosureWithoutTokenIsRefusedAndStoresNothing(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();

        $client->request('POST', '/admin/maps/fleet/close?returnTab=time_rules');

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/maps/fleet/close?returnTab=time_rules');
        $client->followRedirect();
        self::assertSelectorTextContains('p[role="alert"]', ExpiredFormMessage::TEXT);
        $this->assertNull($this->readStoredClosure('fleet'));
    }

    public function testClosureWithAForgedTokenOrTheTokenOfAnotherMapIsRefused(): void
    {
        $client = $this->createClientWithTwoMaps();

        $client->request('POST', '/admin/maps/fleet/close', ['_token' => 'forged']);
        self::assertResponseRedirects('/admin/maps/fleet/close?returnTab=settings');

        $otherMapCrawler = $client->request('GET', '/admin/maps/other_map/close');
        $otherMapToken = $otherMapCrawler->filter('input[name="_token"]')->attr('value');
        $client->request('POST', '/admin/maps/fleet/close', ['_token' => $otherMapToken]);

        self::assertResponseStatusCodeSame(303);
        $this->assertNull($this->readStoredClosure('fleet'));
        $this->assertNull($this->readStoredClosure('other_map'));
    }

    public function testReopeningTokenOfTheClosureFormIsRefused(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);
        $closeCrawler = $client->request('GET', '/admin/maps/fleet/close');
        $closeToken = $closeCrawler->filter('input[name="_token"]')->attr('value');

        $client->request('POST', '/admin/maps/fleet/reopen', ['_token' => $closeToken]);

        self::assertResponseRedirects('/admin/maps/fleet/reopen?returnTab=settings');
        $client->followRedirect();
        self::assertSelectorTextContains('p[role="alert"]', ExpiredFormMessage::TEXT);
        $this->assertNotNull($this->readStoredClosure('fleet'));
    }

    public function testReopeningWithoutAValidTokenKeepsTheClosure(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);

        $client->request('POST', '/admin/maps/fleet/reopen');
        self::assertResponseRedirects('/admin/maps/fleet/reopen?returnTab=settings');

        $client->request('POST', '/admin/maps/fleet/reopen', ['_token' => 'forged']);
        self::assertResponseRedirects('/admin/maps/fleet/reopen?returnTab=settings');

        $this->assertNotNull($this->readStoredClosure('fleet'));
    }

    public function testReopeningMakesTheRulesApplyOnTheNextPublicRefresh(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);
        $this->assertSame('Carte fermée', $this->openPublicPage($client)->closingNotice);

        $client->request('GET', '/admin/maps/fleet/reopen');
        $client->submitForm('Rouvrir la carte');

        self::assertResponseRedirects('/admin/maps/fleet/edit');
        $this->assertNull($this->readStoredClosure('fleet'));
        $this->assertTrue($this->openPublicPage($client)->hasMarkers);
    }

    public function testReopeningAMapThatIsNotClosedStillAnswersWithTheFlash(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();

        $client->request('GET', '/admin/maps/fleet/reopen');
        $client->submitForm('Rouvrir la carte');

        self::assertResponseRedirects('/admin/maps/fleet/edit');
        $crawler = $client->followRedirect();
        $this->assertSame(['La carte « fleet » est rouverte : elle suit de nouveau ses règles horaires.'], $this->readFlashMessages($crawler, 'status'));
    }

    public function testAnUnknownReturnTabFallsBackToTheSettings(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();

        $crawler = $client->request('GET', '/admin/maps/fleet/close?returnTab=https://evil.example');
        $this->assertSame('/admin/maps/fleet/close?returnTab=settings', $crawler->filter('main form')->attr('action'));
        $this->assertSame('/admin/maps/fleet/edit', $crawler->selectLink('Annuler')->attr('href'));

        $client->submitForm('Fermer la carte');
        self::assertResponseRedirects('/admin/maps/fleet/edit');

        $client->request('GET', '/admin/maps/fleet/reopen?returnTab=unknown');
        $client->submitForm('Rouvrir la carte');
        self::assertResponseRedirects('/admin/maps/fleet/edit');
    }

    public function testClosingWritesNoBackupAndLeavesTheUpdateDateAlone(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $this->mockFridayAtNoon();
        $updatedAtBefore = $this->getDatabaseConnection()->fetchOne('SELECT updated_at FROM map_definition WHERE name = ?', ['fleet']);

        $client->request('GET', '/admin/maps/fleet/close');
        $client->submitForm('Fermer la carte');
        $client->request('GET', '/admin/maps/fleet/reopen');
        $client->submitForm('Rouvrir la carte');

        $this->assertSame([], $this->findBackupFileNames());
        $this->assertSame($updatedAtBefore, $this->getDatabaseConnection()->fetchOne('SELECT updated_at FROM map_definition WHERE name = ?', ['fleet']));
    }

    public function testRenamingAClosedMapKeepsItClosed(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $settingsForm = $crawler->selectButton('Enregistrer')->form(['map_settings[name]' => 'convoy']);
        $settingsForm['map_settings[renameConfirmed]']->tick();
        $client->submit($settingsForm);

        self::assertResponseStatusCodeSame(303);
        $this->assertSame(0, $this->fetchMapId('fleet'));
        $this->assertNotNull($this->readStoredClosure('convoy'));
    }

    public function testRenamingAClosedMapOntoTheNameOfALeftoverClosureKeepsItsOwnClosure(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);
        $closureOfFleet = $this->readStoredClosure('fleet');
        $this->storeClosureOfAMissingMap('convoy');

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $settingsForm = $crawler->selectButton('Enregistrer')->form(['map_settings[name]' => 'convoy']);
        $settingsForm['map_settings[renameConfirmed]']->tick();
        $client->submit($settingsForm);

        self::assertResponseRedirects('/admin/maps/convoy/edit');
        $this->assertSame($closureOfFleet, $this->readStoredClosure('convoy'));
        $this->assertSame(1, $this->countRows('map_manual_closure'));
    }

    public function testRenamingAnOpenMapOntoTheNameOfALeftoverClosureKeepsItOpen(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $this->mockFridayAtNoon();
        $this->storeClosureOfAMissingMap('convoy');

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $settingsForm = $crawler->selectButton('Enregistrer')->form(['map_settings[name]' => 'convoy']);
        $settingsForm['map_settings[renameConfirmed]']->tick();
        $client->submit($settingsForm);

        self::assertResponseRedirects('/admin/maps/convoy/edit');
        $this->assertNull($this->readStoredClosure('convoy'));
    }

    public function testCreatingAMapUnderTheNameOfALeftoverClosureGivesAnOpenMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);
        $this->mockFridayAtNoon();
        $this->storeClosureOfAMissingMap('convoy');

        $crawler = $client->request('GET', '/admin/maps/new');
        $client->submit($crawler->selectButton('Créer la carte')->form(['map_settings[name]' => 'convoy']));

        self::assertResponseRedirects('/admin/maps/convoy/objects');
        $this->assertNull($this->readStoredClosure('convoy'));
        $crawler = $client->followRedirect();
        $this->assertCount(1, $crawler->filter('.map-sheet-heading a[data-confirmation-dialog="close-map-dialog"]'));
    }

    public function testDeletingAClosedMapThenCreatingOneOfTheSameNameGivesAnOpenMap(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);

        $crawler = $client->request('GET', '/admin/maps/fleet/delete');
        $client->submit($crawler->selectButton('Supprimer la carte')->form());
        self::assertResponseRedirects('/admin');
        $this->storeMapConfigurations([['mapName' => 'fleet']]);

        $this->assertNull($this->readStoredClosure('fleet'));
        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $this->assertCount(1, $crawler->filter('a[data-confirmation-dialog="close-map-dialog"]'));
    }

    public function testRenamingAClosedMapThenCreatingOneUnderTheOldNameGivesAnOpenMap(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $settingsForm = $crawler->selectButton('Enregistrer')->form(['map_settings[name]' => 'convoy']);
        $settingsForm['map_settings[renameConfirmed]']->tick();
        $client->submit($settingsForm);
        self::assertResponseStatusCodeSame(303);
        $this->storeMapConfigurations([['mapName' => 'fleet']]);

        $this->assertNull($this->readStoredClosure('fleet'));
        $this->assertNotNull($this->readStoredClosure('convoy'));
        $this->assertSame(1, $this->countRows('map_manual_closure'));
    }

    public function testARenameRefusedBecauseTheNameIsTakenKeepsTheClosureUnderTheOldName(): void
    {
        $client = $this->createClientWithTwoMaps();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');
        $settingsForm = $crawler->selectButton('Enregistrer')->form(['map_settings[name]' => 'other_map']);
        $settingsForm['map_settings[renameConfirmed]']->tick();
        $client->submit($settingsForm);

        self::assertResponseStatusCodeSame(422);
        $this->assertNotNull($this->readStoredClosure('fleet'));
        $this->assertSame(['fleet'], $this->getDatabaseConnection()->fetchFirstColumn('SELECT map_name FROM map_manual_closure'));
    }

    public function testDeletingAClosedMapLeavesNoClosureRow(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = $this->mockFridayAtNoon();
        $this->closeStoredMapManually('fleet', $clock->now(), null);

        $crawler = $client->request('GET', '/admin/maps/fleet/delete');
        $client->submit($crawler->selectButton('Supprimer la carte')->form());

        self::assertResponseRedirects('/admin');
        $this->assertSame(0, $this->countRows('map_manual_closure'));
    }

    public function testClosureOfAnUnknownMapShowsTheUnknownMapPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        foreach (['close', 'reopen'] as $action) {
            $crawler = $client->request('GET', '/admin/maps/999/' . $action);
            self::assertResponseStatusCodeSame(404);
            $this->assertSame('Carte introuvable', $crawler->filter('h1')->text());

            $client->request('POST', '/admin/maps/999/' . $action, ['_token' => 'forged']);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testMapNameContainingHtmlIsEscapedOnBothPagesAndInTheDialogs(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => '<b>x<b>']]);
        $encodedName = rawurlencode('<b>x<b>');

        $closeCrawler = $client->request('GET', '/admin/maps/' . $encodedName . '/close');
        self::assertResponseIsSuccessful();
        $this->assertCount(0, $closeCrawler->filter('main b'));
        $this->assertSame('Fermer la carte « <b>x<b> » ?', $closeCrawler->filter('h1')->text());

        $reopenCrawler = $client->request('GET', '/admin/maps/' . $encodedName . '/reopen');
        self::assertResponseIsSuccessful();
        $this->assertCount(0, $reopenCrawler->filter('main b'));

        $editCrawler = $client->request('GET', '/admin/maps/' . $encodedName . '/edit');
        $this->assertCount(0, $editCrawler->filter('dialog b'));
        $this->assertSame('Fermer la carte « <b>x<b> » ?', $editCrawler->filter('dialog#close-map-dialog h2')->text());
    }

    public function testClosureAndReopeningPagesRequireAuthentication(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        foreach (['close', 'reopen'] as $action) {
            $client->request('GET', '/admin/maps/fleet/' . $action);
            self::assertResponseRedirects('/admin/login');

            $client->request('POST', '/admin/maps/fleet/' . $action);
            self::assertResponseRedirects('/admin/login');
        }
    }

    private function createClientWithAMapOpenByItsRules(): KernelBrowser
    {
        return $this->createLoggedInAdministrationClientWithMaps([$this->buildFleetMapConfiguration()]);
    }

    private function createClientWithTwoMaps(): KernelBrowser
    {
        return $this->createLoggedInAdministrationClientWithMaps([
            $this->buildFleetMapConfiguration(),
            ['mapName' => 'other_map', 'time_ranges' => [['days' => ['Monday'], 'startTime' => 'open']]],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFleetMapConfiguration(): array
    {
        return [
            'mapName' => 'fleet',
            'time_ranges' => [
                ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'],
            ],
            'objects' => [
                ['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng', 'enable_sandbox' => true],
            ],
        ];
    }

    private function mockFridayAtNoon(): MockClock
    {
        return static::mockTime(new DateTimeImmutable(self::FRIDAY_AT_NOON, new DateTimeZone('Europe/Paris')));
    }

    private function storeClosureOfAMissingMap(string $mapName): void
    {
        $this->getDatabaseConnection()->executeStatement(
            "INSERT INTO map_manual_closure (map_name, started_at, reopens_at) VALUES (?, '2025-06-01 08:00:00', NULL)",
            [$mapName],
        );
    }

    /**
     * @return array{startedAt: string, reopensAt: string|null}|null
     */
    private function readStoredClosure(string $mapName): ?array
    {
        $this->assertNotFalse($this->getDatabaseConnection()->fetchOne('SELECT id FROM map_definition WHERE name = ?', [$mapName]), 'map ' . $mapName);
        $storedClosure = $this->getDatabaseConnection()->fetchAssociative(
            'SELECT started_at, reopens_at FROM map_manual_closure WHERE map_name = ?',
            [$mapName],
        );
        if (false === $storedClosure) {
            return null;
        }

        return ['startedAt' => $storedClosure['started_at'], 'reopensAt' => $storedClosure['reopens_at']];
    }

    /**
     * @return list<string>
     */
    private function readFlashMessages(Crawler $crawler, string $flashRole): array
    {
        return $crawler->filter(sprintf('body > p[role="%s"]', $flashRole))->each(static fn (Crawler $flash): string => $flash->text());
    }
}
