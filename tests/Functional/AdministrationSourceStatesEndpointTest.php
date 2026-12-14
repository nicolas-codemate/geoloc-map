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
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

class AdministrationSourceStatesEndpointTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use LoggedInAdministrationClientTrait;
    use TemporarySqliteDatabaseTrait;

    private const string QUERY_PARAMETER_VALUE = 'STORED-SECRET-4f9a';

    /**
     * A form sent by Turbo names text/html; the refresh of the states is a fetch() of the browser, which accepts anything.
     */
    private const string TURBO_FORM_ACCEPT_HEADER = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';

    private const array REFRESH_REQUEST_HEADERS = ['HTTP_ACCEPT' => '*/*', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];

    private const array FLEET = [
        'mapName' => 'fleet',
        'objects' => [
            [
                'name' => 'Truck',
                'url' => 'https://api.example.com/truck',
                'query_params' => ['apikey' => self::QUERY_PARAMETER_VALUE],
                'latitude_json_path' => 'lat',
                'longitude_json_path' => 'lng',
            ],
            ['name' => 'Scooter', 'enable_sandbox' => true],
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

    public function testMapEndpointGivesTheHeaderBadgeAndEachObjectStateWithTheMarkerHeader(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET, ['mapName' => 'other_map']], keepKernelBetweenRequests: true);
        static::mockTime(new DateTimeImmutable('2026-03-10 10:00:00'));
        $this->programSource($client, 401);
        $publicPage = $this->refreshPublicPage($client);
        static::mockTime(new DateTimeImmutable('2026-03-10 10:12:00'));
        $publicPage->call('refreshMap');

        $crawler = $client->request('GET', '/admin/maps/fleet/source-states');

        self::assertResponseIsSuccessful();
        $this->assertSame('1', $client->getResponse()->headers->get('X-Source-States-Fragment'));
        $badge = $crawler->filter('[data-source-state-key^="map-"]');
        $this->assertCount(1, $badge);
        $this->assertSame("Sources\u{202F}: 1 source en échec", $badge->text());
        $this->assertStringContainsString('source-state-failing', (string) $badge->attr('class'));

        $truckState = $crawler->filter('[data-source-state-key^="object-"]')->eq(0);
        $this->assertSame('Statut HTTP 401 depuis 12 min', $truckState->text());
        $this->assertStringContainsString('source-state-failing', (string) $truckState->attr('class'));
        $this->assertCount(1, $truckState->filter('time[data-elapsed-time][datetime]'));

        $scooterState = $crawler->filter('[data-source-state-key^="object-"]')->eq(1);
        $this->assertSame("Position reçue il y a moins d'une minute", $scooterState->text());
        $this->assertStringContainsString('source-state-receiving', (string) $scooterState->attr('class'));
        $this->assertCount(2, $crawler->filter('[data-source-state-key^="object-"]'));
    }

    public function testMapEndpointKeysMatchThePageThatItRefreshes(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET]);

        $pageCrawler = $client->request('GET', '/admin/maps/fleet/objects');
        $fragmentCrawler = $client->request('GET', '/admin/maps/fleet/source-states');

        $keysOfThePage = $pageCrawler->filter('[data-source-state-key]')->each(static fn ($element): ?string => $element->attr('data-source-state-key'));
        $keysOfTheFragment = $fragmentCrawler->filter('[data-source-state-key]')->each(static fn ($element): ?string => $element->attr('data-source-state-key'));
        $this->assertSame($keysOfThePage, $keysOfTheFragment);
        $this->assertSame('/admin/maps/fleet/source-states', $pageCrawler->filter('[data-source-states-url]')->attr('data-source-states-url'));
    }

    public function testMapEndpointNeverCallsASourceNorShowsAQueryValueOrHost(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET], keepKernelBetweenRequests: true);
        $sourceRequestCount = 0;
        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);
        $programmableHttpClient->respondWith(static function () use (&$sourceRequestCount): MockResponse {
            ++$sourceRequestCount;

            return new MockResponse('', ['http_code' => 401]);
        });
        $this->refreshPublicPage($client);
        $sourceRequestCountBeforeTheEndpoint = $sourceRequestCount;

        $client->request('GET', '/admin/maps/fleet/source-states');
        $client->request('GET', '/admin/source-states');

        $this->assertSame(1, $sourceRequestCountBeforeTheEndpoint);
        $this->assertSame($sourceRequestCountBeforeTheEndpoint, $sourceRequestCount);
        $this->assertStringNotContainsString(self::QUERY_PARAMETER_VALUE, (string) $client->getResponse()->getContent());
        $this->assertStringNotContainsString('api.example.com', (string) $client->getResponse()->getContent());
    }

    public function testMapEndpointStillAnswersWhenAnObjectCannotBeDecrypted(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET]);
        $this->alterStoredQueryParameters('Truck');

        $crawler = $client->request('GET', '/admin/maps/fleet/source-states');

        self::assertResponseIsSuccessful();
        $this->assertSame('Aucune position reçue', $crawler->filter('[data-source-state-key^="object-"]')->eq(0)->text());
    }

    public function testMapEndpointOfAnUnknownMapIsA404WithoutTheMarkerHeader(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET]);

        $client->request('GET', '/admin/maps/unknown/source-states');

        self::assertResponseStatusCodeSame(404);
        $this->assertFalse($client->getResponse()->headers->has('X-Source-States-Fragment'));
    }

    public function testSourcesStateEndpointGivesOnlyTheHeaderBadgeWithTheMarkerHeader(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET, ['mapName' => 'other_map']], keepKernelBetweenRequests: true);
        $this->programSource($client, 401);
        $this->refreshPublicPage($client);

        $crawler = $client->request('GET', '/admin/maps/fleet/sources-state');

        self::assertResponseIsSuccessful();
        $this->assertSame('1', $client->getResponse()->headers->get('X-Source-States-Fragment'));
        $this->assertCount(1, $crawler->filter('[data-source-state-key]'));
        $badge = $crawler->filter('[data-source-state-key^="map-"]');
        $this->assertCount(1, $badge);
        $this->assertSame("Sources\u{202F}: 1 source en échec", $badge->text());
        $this->assertStringContainsString('source-state-failing', (string) $badge->attr('class'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mapTabsAskingOnlyForTheBadgeProvider(): iterable
    {
        yield 'settings' => ['/admin/maps/fleet/edit'];
        yield 'time rules' => ['/admin/maps/fleet/time-rules'];
    }

    #[DataProvider('mapTabsAskingOnlyForTheBadgeProvider')]
    public function testSourcesStateEndpointKeysMatchThePageThatItRefreshes(string $pagePath): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET]);

        $pageCrawler = $client->request('GET', $pagePath);
        self::assertResponseIsSuccessful();
        $fragmentCrawler = $client->request('GET', '/admin/maps/fleet/sources-state');

        $keysOfThePage = $pageCrawler->filter('[data-source-state-key]')->each(static fn ($element): ?string => $element->attr('data-source-state-key'));
        $keysOfTheFragment = $fragmentCrawler->filter('[data-source-state-key]')->each(static fn ($element): ?string => $element->attr('data-source-state-key'));
        $this->assertSame($keysOfThePage, $keysOfTheFragment);
        $this->assertSame('/admin/maps/fleet/sources-state', $pageCrawler->filter('[data-source-states-url]')->attr('data-source-states-url'));
    }

    public function testSourcesStateEndpointNeverCallsASourceNorShowsAQueryValueOrHost(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET], keepKernelBetweenRequests: true);
        $sourceRequestCount = 0;
        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);
        $programmableHttpClient->respondWith(static function () use (&$sourceRequestCount): MockResponse {
            ++$sourceRequestCount;

            return new MockResponse('', ['http_code' => 401]);
        });
        $this->refreshPublicPage($client);
        $sourceRequestCountBeforeTheEndpoint = $sourceRequestCount;

        $client->request('GET', '/admin/maps/fleet/sources-state');

        $this->assertSame(1, $sourceRequestCountBeforeTheEndpoint);
        $this->assertSame($sourceRequestCountBeforeTheEndpoint, $sourceRequestCount);
        $this->assertStringNotContainsString(self::QUERY_PARAMETER_VALUE, (string) $client->getResponse()->getContent());
        $this->assertStringNotContainsString('api.example.com', (string) $client->getResponse()->getContent());
    }

    public function testSourcesStateEndpointOfAnUnknownMapIsA404WithoutTheMarkerHeader(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET]);

        $client->request('GET', '/admin/maps/unknown/sources-state');

        self::assertResponseStatusCodeSame(404);
        $this->assertFalse($client->getResponse()->headers->has('X-Source-States-Fragment'));
    }

    public function testMapListEndpointGivesOneBadgeWithoutPrefixPerMap(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET, ['mapName' => 'empty_map']], keepKernelBetweenRequests: true);
        $this->programSource($client, 401);
        $this->refreshPublicPage($client);

        $crawler = $client->request('GET', '/admin/source-states');

        self::assertResponseIsSuccessful();
        $this->assertSame('1', $client->getResponse()->headers->get('X-Source-States-Fragment'));
        $badges = $crawler->filter('[data-source-state-key^="map-"]');
        $this->assertCount(2, $badges);
        $this->assertSame('Aucun objet', $badges->eq(0)->text());
        $this->assertSame('1 source en échec', $badges->eq(1)->text());
        $this->assertStringContainsString('source-state-failing', (string) $badges->eq(1)->attr('class'));
    }

    public function testMapListEndpointKeysMatchThePageThatItRefreshes(): void
    {
        $client = $this->createLoggedInAdministrationClientWithMaps([self::FLEET, ['mapName' => 'empty_map']]);

        $pageCrawler = $client->request('GET', '/admin');
        $fragmentCrawler = $client->request('GET', '/admin/source-states');

        $keysOfThePage = $pageCrawler->filter('[data-source-state-key]')->each(static fn ($element): ?string => $element->attr('data-source-state-key'));
        $keysOfTheFragment = $fragmentCrawler->filter('[data-source-state-key]')->each(static fn ($element): ?string => $element->attr('data-source-state-key'));
        $this->assertSame($keysOfThePage, $keysOfTheFragment);
        $this->assertSame('/admin/source-states', $pageCrawler->filter('[data-source-states-url]')->attr('data-source-states-url'));
    }

    public function testEveryEndpointRequiresTheAdministratorToBeLoggedIn(): void
    {
        $this->prepareAdministrationDatabaseWithMaps([self::FLEET]);
        $client = static::createClient();

        $client->request('GET', '/admin/maps/fleet/source-states');
        self::assertResponseRedirects('/admin/login');

        $client->request('GET', '/admin/maps/fleet/sources-state');
        self::assertResponseRedirects('/admin/login');

        $client->request('GET', '/admin/source-states');
        self::assertResponseRedirects('/admin/login');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function endpointAndPageItRefreshesProvider(): iterable
    {
        yield 'map list' => ['/admin/source-states', 'https://localhost/admin'];
        yield 'map' => ['/admin/maps/fleet/source-states', 'https://localhost/admin/maps/fleet/objects'];
        yield 'map badge' => ['/admin/maps/fleet/sources-state', 'https://localhost/admin/maps/fleet/edit'];
    }

    #[DataProvider('endpointAndPageItRefreshesProvider')]
    public function testARefreshWithoutSessionIsNotThePageShownAfterTheLogin(string $endpointPath, string $refreshedPageUrl): void
    {
        $client = $this->createAnonymousAdministrationClientWithMaps([self::FLEET]);

        $client->request('GET', $endpointPath, server: [...self::REFRESH_REQUEST_HEADERS, 'HTTP_REFERER' => $refreshedPageUrl]);
        self::assertResponseRedirects('/admin/login');

        $this->submitLoginForm($client);
        self::assertResponseRedirects('/admin');
    }

    public function testASaveWithoutRefererAfterARefreshWithoutSessionStillReturnsToTheHomePage(): void
    {
        $client = $this->createAnonymousAdministrationClientWithMaps([self::FLEET]);
        $client->request('GET', '/admin/maps/fleet/source-states', server: [...self::REFRESH_REQUEST_HEADERS, 'HTTP_REFERER' => 'https://localhost/admin/maps/fleet/edit']);
        // Without it, the test client would send the address of the refresh as the Referer of the save.
        $client->getHistory()->clear();

        $client->request('POST', '/admin/maps/fleet/edit');
        self::assertResponseRedirects('/admin/login');

        $this->submitLoginForm($client);
        self::assertResponseRedirects('/admin');
    }

    /**
     * @param list<array<string, mixed>> $pivotMapConfigurations
     */
    private function createAnonymousAdministrationClientWithMaps(array $pivotMapConfigurations): KernelBrowser
    {
        $this->prepareAdministrationDatabaseWithMaps($pivotMapConfigurations);
        $client = static::createClient(server: ['HTTP_ACCEPT' => self::TURBO_FORM_ACCEPT_HEADER]);

        $rateLimiterPool = static::getContainer()->get('cache.rate_limiter');
        $this->assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();

        return $client;
    }

    private function submitLoginForm(KernelBrowser $client): void
    {
        $client->request('GET', '/admin/login');
        $client->submitForm('Se connecter', ['_password' => self::ADMIN_PASSWORD]);
    }

    private function programSource(KernelBrowser $client, int $httpStatusCode): void
    {
        $programmableHttpClient = $client->getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);

        $programmableHttpClient->respondWith(
            static fn (): MockResponse => new MockResponse('', ['http_code' => $httpStatusCode]),
        );
    }

    private function refreshPublicPage(KernelBrowser $client): TestLiveComponent
    {
        $visitorClient = new KernelBrowser($client->getKernel());
        $visitorClient->disableReboot();
        $publicPage = $this->createLiveComponent('MapLive', ['mapName' => 'fleet'], $visitorClient);
        $publicPage->call('refreshMap');

        return $publicPage;
    }
}
