<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

class AdministrationMapScheduleStateTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use TemporarySqliteDatabaseTrait;

    protected function tearDown(): void
    {
        $geolocatedObjectsPool = static::getContainer()->get('geolocated_objects');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $geolocatedObjectsPool);
        $geolocatedObjectsPool->clear();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function instantsWithExpectedStateProvider(): iterable
    {
        yield 'Friday during the opening hours' => ['2025-06-13 17:00:00', true];
        yield 'Friday on the last open minute' => ['2025-06-13 18:00:00', true];
        yield 'Friday one minute after the closing hour' => ['2025-06-13 18:01:00', false];
        yield 'Bastille Day on a Monday' => ['2025-07-14 10:00:00', false];
        yield 'Saturday without rule' => ['2025-06-14 10:00:00', false];
    }

    #[DataProvider('instantsWithExpectedStateProvider')]
    public function testTheAdministrationAndThePublicPageAgreeAtTheSameInstant(string $instant, bool $expectedIsOpen): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([
            [
                'mapName' => 'fleet',
                'time_ranges' => [
                    ['days' => ['french_holidays'], 'startTime' => 'closed'],
                    ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'],
                ],
                'objects' => [
                    ['name' => 'Truck', 'url' => 'https://api.example.com/truck', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng', 'enable_sandbox' => true],
                ],
            ],
        ]);
        static::mockTime(new DateTimeImmutable($instant));

        $listCrawler = $client->request('GET', '/admin');
        $isOpenInTheList = 1 === $this->findFleetRow($listCrawler)->filter('.schedule-state-open')->count();

        $timeRulesCrawler = $client->request('GET', $this->timeRulesUrl('fleet'));
        $isOpenInTheSentence = str_starts_with($timeRulesCrawler->filter('[data-schedule-state]')->text(), 'Actuellement ouverte');

        $visitorClient = new KernelBrowser($client->getKernel());
        $publicPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient);
        $publicPageShowsObjects = $publicPage->call('refreshMap')->component()->hasMarkers;

        $this->assertSame($expectedIsOpen, $isOpenInTheList);
        $this->assertSame($expectedIsOpen, $isOpenInTheSentence);
        $this->assertSame($expectedIsOpen, $publicPageShowsObjects);
    }

    private function findFleetRow(Crawler $crawler): Crawler
    {
        $fleetRow = $crawler->filter('tbody tr')->reduce(
            static fn (Crawler $row): bool => 'fleet' === $row->filter('th')->text(),
        );
        $this->assertCount(1, $fleetRow);

        return $fleetRow;
    }

    private function timeRulesUrl(string $mapName): string
    {
        $mapId = (int) $this->getDatabaseConnection()->fetchOne('SELECT id FROM map_definition WHERE name = ?', [$mapName]);

        return '/admin/maps/' . $mapId . '/time-rules';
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
