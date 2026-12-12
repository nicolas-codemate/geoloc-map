<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LoggedInAdministrationClientTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationMapManualClosureStateTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string FRIDAY_AT_NOON = '2025-06-13 12:00:00';

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testAMapClosedByHandIsClosedEverywhereWhileItsRulesAreOpen(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = static::mockTime(new DateTimeImmutable(self::FRIDAY_AT_NOON, new DateTimeZone('Europe/Paris')));
        $this->closeStoredMapManually('fleet', $clock->now(), null);

        $listCrawler = $client->request('GET', '/admin');

        $this->assertSame('Fermée manuellement', $this->findFleetRow($listCrawler)->filter('.schedule-state')->text());
        $this->assertSame(1, $this->findFleetRow($listCrawler)->filter('.schedule-state-closed')->count());
        $this->assertStringContainsString("«\u{202F}Fermée manuellement\u{202F}»", $listCrawler->filter('[data-schedule-state-legend]')->text());
        foreach (['/edit', '/objects', '/time-rules'] as $tabPath) {
            $tabCrawler = $client->request('GET', '/admin/maps/fleet' . $tabPath);
            $this->assertSame('Fermée manuellement', $tabCrawler->filter('.map-sheet-title .schedule-state')->text(), 'tab ' . $tabPath);
        }
        $timeRulesCrawler = $client->request('GET', '/admin/maps/fleet/time-rules');
        $this->assertSame('Actuellement fermée manuellement, jusqu\'à réouverture.', $timeRulesCrawler->filter('[data-schedule-state]')->text());
        $this->assertSame('Carte fermée', $this->openPublicPage($client)->closingNotice);
        $this->assertFalse($this->askPublicPageForMarkers($client));
    }

    public function testTheTimeRulesSentenceNamesTheEndOfTheClosure(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = static::mockTime(new DateTimeImmutable(self::FRIDAY_AT_NOON, new DateTimeZone('Europe/Paris')));
        $this->closeStoredMapManually('fleet', $clock->now(), new DateTimeImmutable('2025-06-13 15:30:00', new DateTimeZone('Europe/Paris')));
        $this->assertSame("Actuellement fermée manuellement, jusqu'à 15h30 aujourd'hui.", $this->readTimeRulesSentence($client));

        $this->closeStoredMapManually('fleet', $clock->now(), new DateTimeImmutable('2025-06-17 08:00:00', new DateTimeZone('Europe/Paris')));
        $this->assertSame("Actuellement fermée manuellement, jusqu'au mardi à 8h.", $this->readTimeRulesSentence($client));

        $this->closeStoredMapManually('fleet', $clock->now(), new DateTimeImmutable('2025-06-24 08:00:00', new DateTimeZone('Europe/Paris')));
        $this->assertSame("Actuellement fermée manuellement, jusqu'au mardi 24/06/2025 à 8h.", $this->readTimeRulesSentence($client));
    }

    public function testTheRulesApplyAgainEverywhereAtTheEndOfTheClosure(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = static::mockTime(new DateTimeImmutable(self::FRIDAY_AT_NOON, new DateTimeZone('Europe/Paris')));
        $this->closeStoredMapManually('fleet', $clock->now(), new DateTimeImmutable('2025-06-13 14:00:00', new DateTimeZone('Europe/Paris')));
        $this->assertSame("Carte fermée, réouverture aujourd'hui à 14h", $this->openPublicPage($client)->closingNotice);
        $this->assertSame('Fermée manuellement', $this->findFleetRow($client->request('GET', '/admin'))->filter('.schedule-state')->text());

        $clock->sleep(2 * 3600);

        $listCrawler = $client->request('GET', '/admin');
        $this->assertSame('Ouverte', $this->findFleetRow($listCrawler)->filter('.schedule-state')->text());
        $headerCrawler = $client->request('GET', '/admin/maps/fleet/edit');
        $this->assertSame("Horaires\u{202F}: ouverte", $headerCrawler->filter('.map-sheet-title .schedule-state')->text());
        $this->assertStringStartsWith('Actuellement ouverte', $this->readTimeRulesSentence($client));
        $this->assertTrue($this->askPublicPageForMarkers($client));
    }

    public function testAnExpiredClosureReadsAsTheRules(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = static::mockTime(new DateTimeImmutable(self::FRIDAY_AT_NOON, new DateTimeZone('Europe/Paris')));
        $this->closeStoredMapManually('fleet', $clock->now()->modify('-3 hours'), $clock->now()->modify('-1 hour'));

        $this->assertStringStartsWith('Actuellement ouverte', $this->readTimeRulesSentence($client));
    }

    public function testAClosureEndingWhileTheRulesAreClosedKeepsTheRulesStateAfterIt(): void
    {
        $client = $this->createClientWithAMapOpenByItsRules();
        $clock = static::mockTime(new DateTimeImmutable('2025-06-13 17:00:00', new DateTimeZone('Europe/Paris')));
        $this->closeStoredMapManually('fleet', $clock->now(), new DateTimeImmutable('2025-06-14 10:00:00', new DateTimeZone('Europe/Paris')));
        $this->assertSame('Carte fermée, réouverture lundi à 8h', $this->openPublicPage($client)->closingNotice);

        $clock->sleep(18 * 3600);

        $this->assertStringStartsWith('Actuellement fermée, aucune règle ne s\'applique à ce jour.', $this->readTimeRulesSentence($client));
        $this->assertSame('Fermée', $this->findFleetRow($client->request('GET', '/admin'))->filter('.schedule-state')->text());
    }

    private function createClientWithAMapOpenByItsRules(): KernelBrowser
    {
        return $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'custom_message' => 'Retour demain',
                'time_ranges' => [
                    ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'],
                ],
                'objects' => [
                    ['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng', 'enable_sandbox' => true],
                ],
            ],
        ]);
    }

    private function readTimeRulesSentence(KernelBrowser $client): string
    {
        return $client->request('GET', '/admin/maps/fleet/time-rules')->filter('[data-schedule-state]')->text();
    }

    private function openPublicPage(KernelBrowser $client): object
    {
        $visitorClient = new KernelBrowser($client->getKernel());

        return $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient)->call('refreshMap')->component();
    }

    private function askPublicPageForMarkers(KernelBrowser $client): bool
    {
        return $this->openPublicPage($client)->hasMarkers;
    }

    private function findFleetRow(Crawler $crawler): Crawler
    {
        $fleetRow = $crawler->filter('tbody tr')->reduce(
            static fn (Crawler $row): bool => 'fleet' === $row->filter('th .map-list-name')->text(),
        );
        $this->assertCount(1, $fleetRow);

        return $fleetRow;
    }
}
