<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

class AdministrationMapListTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testEmptyBaseShowsTheEmptyState(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $crawler = $client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Cartes');
        self::assertSelectorTextContains('main', "Aucune carte pour l'instant.");
        $this->assertCount(0, $crawler->filter('table'));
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

        $editButton = $fleetRow->filter('.table-actions')->children()->first();
        $this->assertSame('a', $editButton->nodeName());
        $this->assertStringContainsString('button', $editButton->attr('class'));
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

    public function testMapNameContainingHtmlIsShownEscapedAndWithoutPublicLink(): void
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
        $this->assertCount(1, $crawler->filter('.table-actions a.button:contains("Modifier")'));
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
        $this->assertSame('État', $crawler->filter('thead th')->eq(1)->text());
        $this->assertSame('Ouverte', $this->findMapRow($crawler, 'open_map')->filter('.schedule-state-open')->text());
        $this->assertSame('Fermée', $this->findMapRow($crawler, 'closed_map')->filter('.schedule-state-closed')->text());
        $this->assertSame('Ouverte', $this->findMapRow($crawler, 'no_rule_map')->filter('.schedule-state-open')->text());
    }

    public function testNavigationMarksTheMapListAsTheCurrentPage(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([]);

        $client->request('GET', '/admin');

        self::assertSelectorTextSame('nav[aria-label="Administration"] a[aria-current="page"]', 'Cartes');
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
