<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\ProgrammableHttpClient;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationMapListTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string UNLINKABLE_MAP_NAME_EXPLANATION = "Modification impossible\u{202F}: le nom contient «\u{202F}/\u{202F}» ou vaut «\u{202F}.\u{202F}» ou «\u{202F}..\u{202F}». Corrigez-le dans un export, puis importez ce fichier.";

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testEmptyBaseWithoutGeolocObjectsShowsTheEmptyState(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([], fn () => $this->replaceGeolocObjectsEnvironmentValue(''));

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Cartes');
        self::assertSelectorTextContains('main', "Aucune carte pour l'instant.");
        self::assertSelectorTextContains('main', "Une carte affiche ses objets géolocalisés à une adresse publique, que vous intégrez dans un site avec son code d'intégration.");
        $this->assertCount(0, $crawler->filter('table'));
        $this->assertCount(0, $crawler->selectLink("Voir l'aperçu de l'import"));
        $this->assertCount(0, $crawler->selectLink('Importer un autre fichier'));
    }

    public function testMapsShowTheirNameCountsPublicLinkAndEmbedCode(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['Monday'], 'startTime' => '08:00', 'endTime' => '18:00'],
                    ['days' => ['Sunday'], 'startTime' => 'closed'],
                ],
                'objects' => [['name' => 'Sandbox car', 'enable_sandbox' => true]],
            ],
            ['mapName' => 'empty_map'],
        ]);

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        $this->assertCount(2, $crawler->filter('tbody tr'));
        $this->assertSame('empty_map', $this->findMapRow($crawler, 'empty_map')->filter('th .map-list-name')->text());

        $fleetRow = $this->findMapRow($crawler, 'fleet');
        $this->assertStringContainsString('1 objet géolocalisé', $fleetRow->text());
        $this->assertStringContainsString('2 règles horaires', $fleetRow->text());
        $this->assertStringContainsString('0 objet géolocalisé', $this->findMapRow($crawler, 'empty_map')->text());

        $editButton = $fleetRow->filter('.table-actions > a.button:first-child');
        $this->assertStringStartsWith('Modifier', $editButton->text());
        $this->assertSame($fleetRow->filter('th .map-list-name')->attr('href'), $editButton->attr('href'));
        $this->assertSelectorTextNotContains('main', "Cliquez sur le nom d'une carte");

        $publicLink = $fleetRow->filter('a[target="_blank"]');
        $this->assertCount(1, $publicLink);
        $this->assertSame('https://localhost/fleet', $publicLink->attr('href'));
        $this->assertSame('noopener noreferrer', $publicLink->attr('rel'));

        $embedCode = $fleetRow->filter('input[readonly]')->attr('value');
        $this->assertSame(
            '<iframe src="https://localhost/fleet" width="100%" height="400" style="border:0" loading="lazy" title="Carte fleet"></iframe>',
            $embedCode,
        );
        $copyButton = $fleetRow->filter('button[data-copy-target]');
        $this->assertCount(1, $copyButton);
        $this->assertSame($fleetRow->filter('input[readonly]')->attr('id'), $copyButton->attr('data-copy-target'));
        $this->assertSame('-1', $fleetRow->filter('input[readonly]')->attr('tabindex'));
        $this->assertSame('true', $fleetRow->filter('[data-embed-code-field]')->attr('aria-hidden'));
        $copyAnnouncement = $fleetRow->filter('[role="status"][data-copy-text-target="announcement"]');
        $this->assertCount(1, $copyAnnouncement);
        $this->assertSame('', trim($copyAnnouncement->text()));
    }

    public function testMapWhoseObjectsCannotBeDecryptedStillListsWithItsObjectCount(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'objects' => [
                    ['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => 'secret']],
                    ['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => ['api_key' => 'secret']],
                ],
            ],
        ]);
        $this->alterStoredQueryParameters('Truck');

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('2 objets géolocalisés', $this->findMapRow($crawler, 'fleet')->text());
    }

    public function testMapNameContainingHtmlAndASlashIsShownEscapedAndWithoutLinks(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => '<b>x</b>']]);

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', (string) $client->getResponse()->getContent());
        $this->assertCount(0, $crawler->filter('main b'));
        $this->assertSame('<b>x</b>', $crawler->filter('tbody th .map-list-name')->text());
        $this->assertSame('Adresse indisponible', $crawler->filter('tbody th .map-list-address')->text());
        $this->assertCount(0, $crawler->filter('tbody a[target="_blank"]'));
        $this->assertCount(0, $crawler->filter('input[readonly]'));
        $this->assertCount(0, $crawler->filter('tbody a'));
        $this->assertSame(
            self::UNLINKABLE_MAP_NAME_EXPLANATION,
            $crawler->filter('.table-actions')->text(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dotSegmentMapNameProvider(): iterable
    {
        yield 'a map named "."' => ['.'];
        yield 'a map named ".."' => ['..'];
    }

    #[DataProvider('dotSegmentMapNameProvider')]
    public function testMapNamedWithDotsIsListedWithoutAdministrationLink(string $dotSegmentMapName): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'fleet'], ['mapName' => $dotSegmentMapName]]);

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        $dotSegmentMapRow = $this->findMapRow($crawler, $dotSegmentMapName);
        $this->assertCount(0, $dotSegmentMapRow->filter('th a'));
        $this->assertCount(0, $dotSegmentMapRow->filter('.table-actions a')->reduce(
            static fn (Crawler $link): bool => str_starts_with($link->text(), 'Modifier'),
        ));
        $this->assertStringContainsString(self::UNLINKABLE_MAP_NAME_EXPLANATION, $dotSegmentMapRow->filter('.table-actions')->text());
        $this->assertSame('/admin/maps/fleet/edit', $this->findMapRow($crawler, 'fleet')->filter('th a.map-list-name')->attr('href'));
    }

    public function testMapNameWithQuotesCannotBreakOutOfTheEmbedCodeTitle(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'a"b&c']]);

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        $this->assertStringEndsWith(
            'title="Carte a&quot;b&amp;c"></iframe>',
            $crawler->filter('input[readonly]')->attr('value'),
        );
    }

    public function testEachMapShowsWhetherItIsOpenOrClosedAtThisMoment(): void
    {
        static::mockTime(new DateTimeImmutable('2025-06-13 17:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'open_map',
                'time_ranges' => [['days' => ['Friday'], 'startTime' => '08:00', 'endTime' => '18:00']],
            ],
            [
                'mapName' => 'closed_map',
                'time_ranges' => [['days' => ['Friday'], 'startTime' => 'closed']],
            ],
            ['mapName' => 'no_rule_map'],
        ]);

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        $this->assertSame('Horaires', $crawler->filter('thead th')->eq(1)->text());
        $this->assertSame('Sources', $crawler->filter('thead th')->eq(2)->text());
        $this->assertSame('Ouverte', $this->findMapRow($crawler, 'open_map')->filter('.schedule-state-open')->text());
        $this->assertSame('Fermée', $this->findMapRow($crawler, 'closed_map')->filter('.schedule-state-closed')->text());
        $this->assertSame('Ouverte', $this->findMapRow($crawler, 'no_rule_map')->filter('.schedule-state-open')->text());
    }

    public function testListDatesTheScheduleStateAndLegendsOpenAndClosed(): void
    {
        static::mockTime(new DateTimeImmutable('2025-06-13 17:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([['mapName' => 'open_map']]);

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains(
            '.page-heading',
            "1 carte. Horaires à 17h : rechargez la page pour les actualiser. L'état des sources vient des visites de la page publique : sans visite, il n'évolue pas.",
        );
        $this->assertSame(
            "« Ouverte » : la page publique montre les objets géolocalisés. « Fermée » : elle affiche « Carte fermée », avec la prochaine réouverture quand elle est connue. « Fermée manuellement » : fermée depuis l'administration, quelles que soient ses règles horaires.",
            $crawler->filter('[data-schedule-state-legend]')->text(),
        );
    }

    public function testLegendPromisesTheReopeningOnlyWhenItIsKnownSinceAMapClosedEveryDayShowsNone(): void
    {
        static::mockTime(new DateTimeImmutable('2025-06-14 10:00:00'));
        $client = $this->createLoggedInAdministrationClientWithMaps([[
            'mapName' => 'closed_every_day',
            'time_ranges' => [['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], 'startTime' => 'closed']],
        ]], keepKernelBetweenRequests: true);

        $listCrawler = $client->request('GET', '/admin');
        $publicCrawler = $this->createVisitorClient($client)->request('GET', '/closed_every_day');

        $this->assertSame('Fermée', $this->findMapRow($listCrawler, 'closed_every_day')->filter('.schedule-state-closed')->text());
        $this->assertStringContainsString('avec la prochaine réouverture quand elle est connue', $listCrawler->filter('[data-schedule-state-legend]')->text());
        $this->assertSame(
            ['Carte fermée'],
            $publicCrawler->filter('.map-overlay .overlay-text')->each(static fn (Crawler $overlayLine): string => $overlayLine->text()),
        );
    }

    public function testEachMapShowsTheStateOfItsSourcesApartFromItsSchedule(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'failing_map',
                'objects' => [
                    ['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
                    ['name' => 'Scooter', 'enable_sandbox' => true],
                ],
            ],
            [
                'mapName' => 'waiting_map',
                'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng']],
            ],
            ['mapName' => 'empty_map'],
        ], keepKernelBetweenRequests: true);
        $this->makeSourceFailThroughThePublicPage($client, 'failing_map');

        $listCrawler = $client->request('GET', '/admin');

        $failingSources = $this->findMapRow($listCrawler, 'failing_map')->filter('[data-map-sources-state]');
        $this->assertSame('1 source en échec', $failingSources->text());
        $this->assertStringContainsString('source-state-failing', (string) $failingSources->attr('class'));
        $this->assertSame('Aucune position reçue', $this->findMapRow($listCrawler, 'waiting_map')->filter('[data-map-sources-state]')->text());
        $this->assertSame('Aucun objet', $this->findMapRow($listCrawler, 'empty_map')->filter('[data-map-sources-state]')->text());

        foreach (['edit', 'objects', 'time-rules'] as $tabPath) {
            $headerCrawler = $client->request('GET', '/admin/maps/failing_map/' . $tabPath);

            self::assertResponseIsSuccessful();
            $this->assertSame("Horaires\u{202F}: ouverte", $headerCrawler->filter('.map-sheet-title .schedule-state')->text());
            $this->assertSame("Sources\u{202F}: 1 source en échec", $headerCrawler->filter('.map-sheet-title [data-map-sources-state]')->text());
        }
    }

    public function testMapWhoseSourcesAllReceivedAPositionShowsItInTheListAndTheHeader(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            ['mapName' => 'simulated_map', 'objects' => [['name' => 'Scooter', 'enable_sandbox' => true]]],
        ], keepKernelBetweenRequests: true);
        $this->createLiveComponent('MapLive', ['mapName' => 'simulated_map'], $this->createVisitorClient($client))->call('refreshMap');

        $listCrawler = $client->request('GET', '/admin');
        $headerCrawler = $client->request('GET', '/admin/maps/simulated_map/edit');

        $this->assertSame('Positions reçues', $this->findMapRow($listCrawler, 'simulated_map')->filter('[data-map-sources-state].source-state-receiving')->text());
        $this->assertSame("Sources\u{202F}: positions reçues", $headerCrawler->filter('.map-sheet-title [data-map-sources-state].source-state-receiving')->text());
    }

    public function testMapWhoseObjectsCannotBeDecryptedStillShowsItsSourcesState(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'objects' => [['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'query_params' => ['api_key' => 'secret']]],
            ],
        ]);
        $this->alterStoredQueryParameters('Truck');

        $listCrawler = $client->request('GET', '/admin');
        $headerCrawler = $client->request('GET', '/admin/maps/fleet/objects');

        self::assertResponseIsSuccessful();
        $this->assertSame('Aucune position reçue', $this->findMapRow($listCrawler, 'fleet')->filter('[data-map-sources-state]')->text());
        $this->assertSame("Sources\u{202F}: aucune position reçue", $headerCrawler->filter('.map-sheet-title [data-map-sources-state]')->text());
    }

    public function testNavigationMarksTheMapListAsTheCurrentPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $client->request('GET', '/admin');

        self::assertSelectorTextSame('nav[aria-label="Administration"] a[aria-current="page"]', 'Cartes');
    }

    private function createVisitorClient(KernelBrowser $client): KernelBrowser
    {
        $visitorClient = new KernelBrowser($client->getKernel());
        $visitorClient->disableReboot();

        return $visitorClient;
    }

    private function makeSourceFailThroughThePublicPage(KernelBrowser $client, string $mapName): void
    {
        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);
        $programmableHttpClient->respondWith(static fn (): MockResponse => new MockResponse('', ['http_code' => 401]));

        $this->createLiveComponent('MapLive', ['mapName' => $mapName], $this->createVisitorClient($client))->call('refreshMap');
    }

    private function findMapRow(Crawler $crawler, string $mapName): Crawler
    {
        $mapRow = $crawler->filter('tbody tr')->reduce(
            static fn (Crawler $row): bool => $row->filter('th .map-list-name')->text() === $mapName,
        );
        $this->assertCount(1, $mapRow);

        return $mapRow;
    }
}
