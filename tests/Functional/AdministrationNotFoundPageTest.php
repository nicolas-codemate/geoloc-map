<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\AdministrationSecurityHeadersAssertionsTrait;
use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class AdministrationNotFoundPageTest extends WebTestCase
{
    use AdministrationSecurityHeadersAssertionsTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string UNKNOWN_BACKUP_ID = '20261206T090000.000000Z-manual-1maps';

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unknownAdministrationAddressProvider(): iterable
    {
        yield 'unknown object' => ['GET', '/admin/maps/fleet/objects/999/edit'];
        yield 'deletion page of an unknown object' => ['GET', '/admin/maps/fleet/objects/999/delete'];
        yield 'deletion page of an unknown backup' => ['GET', '/admin/backups/' . self::UNKNOWN_BACKUP_ID . '/delete'];
        yield 'download of an unknown backup' => ['POST', '/admin/backups/' . self::UNKNOWN_BACKUP_ID . '/download'];
        yield 'refused method on the maps page' => ['POST', '/admin'];
        yield 'unknown path' => ['GET', '/admin/unknown/page'];
    }

    #[DataProvider('unknownAdministrationAddressProvider')]
    public function testUnknownAddressShowsTheAdministrationNotFoundPageInFrench(string $httpMethod, string $path): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet', 'objects' => [['name' => 'Truck', 'enable_sandbox' => true]]]]);

        $crawler = $client->request($httpMethod, $path);

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextSame('main h1', 'Page introuvable');
        self::assertPageTitleSame('Page introuvable — geoloc-map');
        $backLink = $crawler->filter('main a.button');
        $this->assertSame('Voir la liste des cartes', $backLink->text());
        $this->assertSame('/admin', $backLink->attr('href'));
        self::assertSelectorTextSame('main section p', "Aucune page de l'administration ne répond à cette adresse. Elle désigne peut-être un objet ou une sauvegarde qui n'existe plus\u{202F}: l'adresse d'un objet change à chaque import et à chaque restauration.");
        self::assertSelectorExists('header.app-header nav[aria-label="Administration"]');
        self::assertResponseHasAdministrationSecurityHeaders($client);
    }

    public function testUnknownAddressIsStillLoggedByTheErrorListenerWithoutItsQueryString(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']], keepKernelBetweenRequests: true);
        $requestLogger = static::getContainer()->get('monolog.logger.request');
        $this->assertInstanceOf(Logger::class, $requestLogger);
        $requestLogHandler = new TestHandler();
        $requestLogger->pushHandler($requestLogHandler);

        $client->request('GET', '/admin/unknown/page?access_token=secret-query-value');

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextSame('main h1', 'Page introuvable');
        $warningRecords = array_values(array_filter(
            $requestLogHandler->getRecords(),
            static fn ($loggedRecord): bool => Level::Warning === $loggedRecord->level,
        ));
        $this->assertCount(1, $warningRecords);
        $this->assertStringContainsString('NotFoundHttpException', $warningRecords[0]->message);
        $warningRecordsText = json_encode($warningRecords, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('secret-query-value', $warningRecordsText);
        $this->assertStringNotContainsString('access_token', $warningRecordsText);
    }

    public function testBadRequestUnderTheAdministrationKeepsItsOwnAnswer(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $client->request('POST', '/admin/backups/create', ['_token' => ['not-a-scalar-value']]);

        self::assertResponseStatusCodeSame(400);
        self::assertSelectorNotExists('main h1');
    }

    public function testUnknownMapKeepsItsOwnPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $client->request('GET', '/admin/maps/unknown/edit');

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextSame('main h1', 'Carte introuvable');
    }

    public function testFlashMessageWaitingInTheSessionSurvivesTheNotFoundPageOfASourceTestAndShowsOnTheNextPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([[
            'mapName' => 'fleet',
            'objects' => [
                [
                    'name' => 'Truck',
                    'url' => 'https://api.example.com/truck',
                    'query_params' => ['device_id' => 'truck-42'],
                    'latitude_json_path' => 'lat',
                    'longitude_json_path' => 'lng',
                ],
                ['name' => 'Van', 'enable_sandbox' => true],
            ],
        ]]);
        $truckId = (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM geolocated_object_definition WHERE name = ?', ['Truck']);

        $editPageOfFirstTab = $client->request('GET', '/admin/maps/fleet/objects/' . $truckId . '/edit');
        $sourceTestUrl = (string) $editPageOfFirstTab->filter('button[data-geolocation-source-test-url]')->attr('data-geolocation-source-test-url');
        $editFormValuesOfFirstTab = $editPageOfFirstTab->selectButton("Enregistrer l'objet")->form()->getPhpValues();

        $deletionPageOfSecondTab = $client->request('GET', '/admin/maps/fleet/objects/' . $truckId . '/delete');
        $client->submit($deletionPageOfSecondTab->selectButton('Supprimer définitivement')->form());
        self::assertResponseRedirects('/admin/maps/fleet/objects', 303);

        $client->request('POST', $sourceTestUrl, $editFormValuesOfFirstTab);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextSame('main h1', 'Page introuvable');
        self::assertSelectorNotExists('.flash-message');

        $objectListPage = $client->request('GET', '/admin/maps/fleet/objects');
        self::assertResponseIsSuccessful();
        $flashMessageTexts = $objectListPage->filter('.flash-message')->each(static fn ($flashMessageParagraph): string => $flashMessageParagraph->text());
        $this->assertSame(["L'objet «\u{202F}Truck\u{202F}» a été supprimé de la carte «\u{202F}fleet\u{202F}»."], $flashMessageTexts);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function disabledAdministrationStorageModeProvider(): iterable
    {
        yield 'json mode' => ['json'];
        yield 'database mode without password hash' => ['database'];
    }

    #[DataProvider('disabledAdministrationStorageModeProvider')]
    public function testDisabledAdministrationKeepsTheGenericNotFoundPageWithoutSession(string $storageMode): void
    {
        $this->useTemporarySqliteDatabase($storageMode);
        $this->replaceAdminPasswordHashEnvironmentValue('');
        $client = static::createClient();

        $client->request('GET', '/admin/maps/fleet/objects/999/edit');

        self::assertResponseStatusCodeSame(404);
        $this->assertGenericNotFoundPage($client);
        $this->assertSame([], $client->getResponse()->headers->getCookies());
    }

    public function testAnonymousVisitorIsStillSentToTheLoginPage(): void
    {
        $client = $this->createAnonymousAdministrationClient();

        $client->request('GET', '/admin/unknown/page');

        self::assertResponseRedirects('/admin/login');
    }

    public function testPublicUnknownAddressKeepsTheGenericNotFoundPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet']]);

        $client->request('GET', '/unknown_map');

        self::assertResponseStatusCodeSame(404);
        $this->assertGenericNotFoundPage($client);
    }

    /**
     * The generic page of the test environment shows the source of this test, so only its title and structure tell it apart.
     */
    private function assertGenericNotFoundPage(KernelBrowser $client): void
    {
        $this->assertStringNotContainsString('geoloc-map', $client->getCrawler()->filter('title')->text());
        self::assertSelectorNotExists('header.app-header');
    }

    private function createAnonymousAdministrationClient(): KernelBrowser
    {
        $this->prepareAdministrationDatabaseWithMaps([]);

        return static::createClient();
    }
}
