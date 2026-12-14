<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Enum\ConfigurationBackupReason;
use App\Form\ExpiredFormMessage;
use App\Service\ConfigurationBackupRecorder;
use App\Tests\Support\AdministrationPageAssertionsTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

class AdministrationMapDeleteTest extends WebTestCase
{
    use AdministrationPageAssertionsTrait;
    use ClockSensitiveTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testConfirmationPageShowsTheNameAndTheCountsAndDeletesNothing(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();

        $crawler = $client->request('GET', '/admin/maps/fleet/delete');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Supprimer la carte « fleet » ?');
        $this->assertSame(
            "La suppression efface aussi son contenu : 1 objet géolocalisé et 2 règles horaires. Son adresse publique /fleet ne fonctionnera plus, y compris sur les sites où la carte est intégrée.",
            $crawler->filter('main section p')->eq(0)->text(),
        );
        $this->assertSame(
            "La configuration actuelle est d'abord sauvegardée, sauf si des objets ne peuvent pas être déchiffrés : pour récupérer la carte, restaurez cette sauvegarde depuis Sauvegardes.",
            $crawler->filter('main section p')->eq(1)->text(),
        );
        $this->assertSame('/admin/backups', $crawler->filter('main section p')->eq(1)->filter('a')->attr('href'));
        $this->assertSame('Supprimer la carte', $crawler->filter('form button.danger')->text());
        $this->assertSame('/admin/maps/fleet/edit', $crawler->selectLink('Annuler')->attr('href'));
        $this->assertCancelIsTheFirstControlOfTheEndAlignedButtonRow($crawler);
        $this->assertSame(2, $this->countRows('map_definition'));
    }

    public function testConfirmationPageUsesTheSingularAndZeroForms(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();

        $crawler = $client->request('GET', '/admin/maps/other_map/delete');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            "La suppression efface aussi son contenu : 0 objet géolocalisé et 1 règle horaire. Son adresse publique /other_map ne fonctionnera plus, y compris sur les sites où la carte est intégrée.",
            $crawler->filter('main section p')->eq(0)->text(),
        );
    }

    public function testConfirmationPageOfAMapWithoutObjectNorRuleAnnouncesNoContentToErase(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'empty_map']]);

        $crawler = $client->request('GET', '/admin/maps/empty_map/delete');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            'Son adresse publique /empty_map ne fonctionnera plus, y compris sur les sites où la carte est intégrée.',
            $crawler->filter('main section p')->eq(0)->text(),
        );
    }

    public function testDeletionWithTheTokenOfTheConfirmationPageRemovesTheMapItsRulesAndItsObjects(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-12 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        $fleetId = $this->fetchMapId('fleet');
        $client->request('GET', '/fleet');
        self::assertResponseIsSuccessful();

        $crawler = $client->request('GET', '/admin/maps/fleet/delete');
        $client->submit($crawler->selectButton('Supprimer la carte')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin');
        $crawler = $client->followRedirect();
        $this->assertSame(
            ["La carte « fleet » a été supprimée. L'état précédent est dans la sauvegarde « Avant suppression » du 12/12/2026 10:00:00."],
            $this->readFlashMessages($crawler, 'status'),
        );
        $this->assertSame([], $this->readFlashMessages($crawler, 'alert'));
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

        $client->request('POST', '/admin/maps/fleet/delete');

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/maps/fleet/delete');
        $client->followRedirect();
        self::assertSelectorTextContains('p[role="alert"]', ExpiredFormMessage::TEXT);
        $this->assertNothingWasDeleted();
    }

    public function testDeletionWithAWrongTokenIsRefusedAndKeepsEverything(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();

        $client->request('POST', '/admin/maps/fleet/delete', ['_token' => 'forged']);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/admin/maps/fleet/delete');
        $this->assertNothingWasDeleted();
    }

    public function testTokenOfAnotherMapDoesNotDeleteThisMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        $otherMapCrawler = $client->request('GET', '/admin/maps/other_map/delete');
        $otherMapToken = $otherMapCrawler->filter('input[name="_token"]')->attr('value');

        $client->request('POST', '/admin/maps/fleet/delete', ['_token' => $otherMapToken]);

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

        $crawler = $client->request('GET', '/admin/maps/fleet/delete');
        self::assertResponseIsSuccessful();
        $client->submit($crawler->selectButton('Supprimer la carte')->form());

        self::assertResponseRedirects('/admin');
        $this->assertSame(0, $this->countRows('map_definition'));
        $this->assertSame(0, $this->countRows('geolocated_object_definition'));
        $this->assertSame([], $this->findBackupFileNames());
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame(['La carte « fleet » a été supprimée.'], $this->readFlashMessages($redirectedCrawler, 'status'));
        $this->assertSame(
            ["Aucune sauvegarde de l'état précédent : des objets ne peuvent pas être déchiffrés (carte « fleet », objet « Van »)."],
            $this->readFlashMessages($redirectedCrawler, 'alert'),
        );
    }

    public function testDeletionNamesTheNewestBackupWhenItAlreadyHoldsTheCurrentConfiguration(): void
    {
        static::mockTime(new DateTimeImmutable('2026-12-12 09:00:00'));
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        $configurationBackupRecorder = static::getContainer()->get(ConfigurationBackupRecorder::class);
        $this->assertInstanceOf(ConfigurationBackupRecorder::class, $configurationBackupRecorder);
        $manualRecordingResult = $configurationBackupRecorder->record(ConfigurationBackupReason::Manual);
        $this->assertNotNull($manualRecordingResult->backup);

        static::mockTime(new DateTimeImmutable('2026-12-12 10:00:00'));
        $crawler = $client->request('GET', '/admin/maps/fleet/delete');
        $client->submit($crawler->selectButton('Supprimer la carte')->form());

        self::assertResponseRedirects('/admin');
        $backupFileNames = $this->findBackupFileNames();
        $this->assertCount(2, $backupFileNames);
        $this->assertSame($manualRecordingResult->backup->id . '.json.enc', $backupFileNames[0]);
        $this->assertStringContainsString('-modification-1maps', $backupFileNames[1]);
        $this->assertSame(
            ["La carte « fleet » a été supprimée. L'état précédent est dans la sauvegarde « Manuel » du 12/12/2026 09:00:00."],
            $this->readFlashMessages($client->followRedirect(), 'status'),
        );
    }

    public function testDeletionGoesOnWhenTheBackupBeforeItCannotBeWritten(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();
        touch($this->getTemporarySqliteDirectory() . '/backups');

        $crawler = $client->request('GET', '/admin/maps/fleet/delete');
        $client->submit($crawler->selectButton('Supprimer la carte')->form());

        self::assertResponseRedirects('/admin');
        $this->assertSame(1, $this->countRows('map_definition'));
        $redirectedCrawler = $client->followRedirect();
        $this->assertSame(['La carte « fleet » a été supprimée.'], $this->readFlashMessages($redirectedCrawler, 'status'));
        $this->assertSame(
            [
                "Aucune sauvegarde de l'état précédent : elle n'a pas pu être écrite.",
                "Les modifications sont enregistrées, mais la sauvegarde automatique a échoué : l'erreur est journalisée.",
            ],
            $this->readFlashMessages($redirectedCrawler, 'alert'),
        );
    }

    public function testDeleteOfAnUnknownMapShowsTheUnknownMapPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin/maps/999/delete');
        self::assertResponseStatusCodeSame(404);
        $this->assertSame('Carte introuvable', $crawler->filter('h1')->text());

        $client->request('POST', '/admin/maps/999/delete', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testMapNameContainingHtmlIsEscapedOnTheConfirmationPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => '<b>x<b>']]);

        $crawler = $client->request('GET', '/admin/maps/' . rawurlencode('<b>x<b>') . '/delete');

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('&lt;b&gt;x&lt;b&gt;', (string) $client->getResponse()->getContent());
        $this->assertCount(0, $crawler->filter('main b'));
    }

    public function testDeletePageRequiresAuthentication(): void
    {
        $this->useTemporarySqliteDatabase('database');
        $this->replaceAdminPasswordHashEnvironmentValue(self::hashAdminPassword());
        $client = static::createClient();

        $client->request('GET', '/admin/maps/fleet/delete');
        self::assertResponseRedirects('/admin/login');

        $client->request('POST', '/admin/maps/fleet/delete');
        self::assertResponseRedirects('/admin/login');
    }

    public function testSettingsPageLinksToTheConfirmationPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        $this->assertSame('/admin/maps/fleet/delete', $crawler->filter('.danger-zone a')->attr('href'));
        $this->assertSame('Supprimer la carte fleet', $crawler->filter('.danger-zone a')->text());
    }

    public function testSettingsPageHoldsTheConfirmationInADialogWithTheSameContent(): void
    {
        $client = $this->createLoggedInAdministrationClientWithTwoMaps();

        $crawler = $client->request('GET', '/admin/maps/fleet/edit');

        $deleteLink = $crawler->filter('.danger-zone a[data-confirmation-dialog="delete-map-dialog"]');
        $this->assertSame('/admin/maps/fleet/delete', $deleteLink->attr('href'));
        $dialog = $crawler->filter('dialog#delete-map-dialog');
        $this->assertCount(1, $dialog);
        $this->assertSame('delete-map-dialog-title', $dialog->attr('aria-labelledby'));
        $this->assertSame('Supprimer la carte « fleet » ?', $dialog->filter('h2')->text());
        $this->assertSame(
            "La suppression efface aussi son contenu : 1 objet géolocalisé et 2 règles horaires. Son adresse publique /fleet ne fonctionnera plus, y compris sur les sites où la carte est intégrée.",
            $dialog->filter('p')->eq(0)->text(),
        );
        $this->assertSame(
            "La configuration actuelle est d'abord sauvegardée, sauf si des objets ne peuvent pas être déchiffrés : pour récupérer la carte, restaurez cette sauvegarde depuis Sauvegardes.",
            $dialog->filter('p')->eq(1)->text(),
        );
        $firstControl = $this->assertCancelIsTheFirstControlOfTheEndAlignedButtonRow($dialog);
        $this->assertTrue($firstControl->matches('button[autofocus][data-confirmation-dialog-close]'));
        $this->assertSame(2, $this->countRows('map_definition'));

        $client->submit($dialog->selectButton('Supprimer la carte')->form());

        self::assertResponseRedirects('/admin');
        $this->assertSame(1, $this->countRows('map_definition'));
    }

    public function testMapNameContainingHtmlIsEscapedInTheDialogOfTheSettingsPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => '<b>x<b>']]);

        $crawler = $client->request('GET', '/admin/maps/' . rawurlencode('<b>x<b>') . '/edit');

        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('dialog b'));
        $this->assertSame('Supprimer la carte « <b>x<b> » ?', $crawler->filter('dialog#delete-map-dialog h2')->text());
    }

    /**
     * @return list<string>
     */
    private function readFlashMessages(Crawler $crawler, string $flashRole): array
    {
        return $crawler->filter(sprintf('body > p[role="%s"]', $flashRole))->each(static fn (Crawler $flash): string => $flash->text());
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
}
