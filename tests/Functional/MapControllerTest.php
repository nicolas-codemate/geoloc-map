<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\MutableMapConfigurationSource;
use App\Tests\Support\ProgrammableHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Functional tests for MapController HTTP responses.
 *
 * Note: the first render of the LiveComponent calls no source: positions come with the first refreshMap request of the browser.
 * For testing time range logic, see TimeRuleIntegrationTest which tests the business logic directly.
 * These tests verify:
 * - Correct HTTP responses (200/404)
 * - Map configuration loading
 * - LiveComponent presence in the rendered HTML
 */
class MapControllerTest extends WebTestCase
{
    public function testMapNotFoundReturns404(): void
    {
        $client = static::createClient();
        $client->request('GET', '/non_existent_map');

        self::assertResponseStatusCodeSame(404);
    }

    public function testMapPageKeepsThePreloadOfItsEarlyHintsWithoutTheMarkerIcon(): void
    {
        $client = static::createClient();
        $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        $linkHeaders = implode(',', $client->getResponse()->headers->all('link'));
        $this->assertMatchesRegularExpression('#</assets/vendor/leaflet/dist/leaflet\.min-[^>]+\.css>; rel="preload"; as="style"#', $linkHeaders);
        $this->assertStringNotContainsString('marker-icon', $linkHeaders);
    }

    public function testUnknownMapGetsNoEarlyHints(): void
    {
        $client = static::createClient();
        $client->request('GET', '/non_existent_map');

        self::assertResponseStatusCodeSame(404);
        $this->assertStringNotContainsString('leaflet', implode(',', $client->getResponse()->headers->all('link')));
    }

    public function testMapAlwaysOpenReturns200(): void
    {
        $client = static::createClient();
        $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="live"]');
        self::assertSelectorExists('.map-overlay');
    }

    public function testMapNamesItsZoomButtonsInFrench(): void
    {
        $client = static::createClient();
        $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        $responseContent = (string) $client->getResponse()->getContent();
        $this->assertStringContainsString('&quot;zoomInTitle&quot;:&quot;Zoomer&quot;', $responseContent);
        $this->assertStringContainsString('&quot;zoomOutTitle&quot;:&quot;D\u00e9zoomer&quot;', $responseContent);
        $this->assertStringNotContainsString('Zoom in', $responseContent);
        $this->assertStringNotContainsString('Zoom out', $responseContent);
    }

    public function testMapWeekdaysReturns200(): void
    {
        $client = static::createClient();
        $client->request('GET', '/test_map_weekdays');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="live"]');
    }

    public function testMapHolidaysReturns200(): void
    {
        $client = static::createClient();
        $client->request('GET', '/test_map_holidays');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="live"]');
    }

    public function testMapWithValuesOfAWrongTypeReturns200WithTheDefaults(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mutableSource = static::getContainer()->get(MutableMapConfigurationSource::class);
        $this->assertInstanceOf(MutableMapConfigurationSource::class, $mutableSource);
        $mutableSource->replaceMapConfigurations([[
            'mapName' => 'wrong_types',
            'refresh_interval' => '5000',
            'default_latitude' => '48.8575',
            'time_ranges' => [],
            'objects' => [['name' => 42, 'enable_sandbox' => true]],
        ]]);

        $crawler = $client->request('GET', '/wrong_types');

        self::assertResponseIsSuccessful();
        $liveProps = json_decode((string) $crawler->filter('[data-live-props-value]')->attr('data-live-props-value'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(5000, $liveProps['refreshInterval']);
    }

    public function testMapPageCallsNoSourceAndWaitsForTheFirstRefresh(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $mutableSource = static::getContainer()->get(MutableMapConfigurationSource::class);
        $this->assertInstanceOf(MutableMapConfigurationSource::class, $mutableSource);
        $mutableSource->replaceMapConfigurations([[
            'mapName' => 'real_source',
            'time_ranges' => [],
            'objects' => [['name' => 'Delivery van', 'url' => 'https://a.test/position', 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng']],
        ]]);
        $sourceCallsCount = 0;
        $programmableHttpClient = static::getContainer()->get(ProgrammableHttpClient::class);
        $this->assertInstanceOf(ProgrammableHttpClient::class, $programmableHttpClient);
        $programmableHttpClient->respondWith(static function () use (&$sourceCallsCount): MockResponse {
            ++$sourceCallsCount;

            return new MockResponse('{"lat": 48.1, "lng": 2.1}');
        });

        $crawler = $client->request('GET', '/real_source');

        self::assertResponseIsSuccessful();
        $this->assertSame(0, $sourceCallsCount);
        $liveProps = json_decode((string) $crawler->filter('[data-live-props-value]')->attr('data-live-props-value'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($liveProps['isLoading']);
        $this->assertSame([], $liveProps['map']['markers']);
        self::assertSelectorTextContains('.map-overlay', 'Chargement en cours');
    }

    public function testMapPageDeclaresTheMobileViewport(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            'width=device-width, initial-scale=1',
            $crawler->filter('head meta[name="viewport"]')->attr('content'),
        );
    }

    public function testMapContainsLeafletMap(): void
    {
        $client = static::createClient();
        $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        // Check that Leaflet map container is rendered
        self::assertSelectorExists('[data-controller~="symfony--ux-leaflet-map--map"]');
    }

    public function testMapHasRefreshInterval(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();
        // The map controller schedules each refreshMap after the previous one ends: the poll of the Live component would queue them
        self::assertSelectorNotExists('[data-poll]');
        $liveProps = json_decode((string) $crawler->filter('[data-live-props-value]')->attr('data-live-props-value'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(5000, $liveProps['refreshInterval']);
    }

    public function testMapDefaultHeightIsViewportHeight(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open');

        self::assertResponseIsSuccessful();

        // Check that the map uses 100vh by default (no height query param)
        $mapElement = $crawler->filter('[data-controller~="symfony--ux-leaflet-map--map"]');
        $style = $mapElement->attr('style');
        $this->assertStringContainsString('height: 100vh', $style);

        // Check that the overlay also uses 100vh
        $html = $crawler->html();
        $this->assertStringContainsString('height: 100vh', $html);
    }

    public function testMapCustomHeightFromQueryParam(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open?height=500');

        self::assertResponseIsSuccessful();

        // Check that the map uses the custom height in pixels
        $mapElement = $crawler->filter('[data-controller~="symfony--ux-leaflet-map--map"]');
        $style = $mapElement->attr('style');
        $this->assertStringContainsString('height: 500px', $style);

        // Check that the overlay also uses the custom height
        $html = $crawler->html();
        $this->assertStringContainsString('height: 500px', $html);
    }

    public function testMapCustomHeightDifferentValue(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open?height=800');

        self::assertResponseIsSuccessful();

        // Check that the map uses 800px
        $mapElement = $crawler->filter('[data-controller~="symfony--ux-leaflet-map--map"]');
        $style = $mapElement->attr('style');
        $this->assertStringContainsString('height: 800px', $style);
    }

    public function testMaximumHeightIsKept(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open?height=10000');

        self::assertResponseIsSuccessful();
        $mapStyle = (string) $crawler->filter('[data-controller~="symfony--ux-leaflet-map--map"]')->attr('style');
        $this->assertStringContainsString('height: 10000px', $mapStyle);
    }

    #[DataProvider('invalidHeightQueryStringProvider')]
    public function testInvalidHeightFallsBackToViewportHeight(string $invalidHeightQueryString): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_open?'.$invalidHeightQueryString);

        self::assertResponseIsSuccessful();
        $mapStyle = (string) $crawler->filter('[data-controller~="symfony--ux-leaflet-map--map"]')->attr('style');
        $this->assertStringContainsString('height: 100vh', $mapStyle);
        $overlayStyle = (string) $crawler->filter('.map-overlay')->attr('style');
        $this->assertStringContainsString('height: 100vh', $overlayStyle);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidHeightQueryStringProvider(): iterable
    {
        yield 'zero' => ['height=0'];
        yield 'negative' => ['height=-50'];
        yield 'empty' => ['height='];
        yield 'not a number' => ['height=abc'];
        yield 'decimal' => ['height=500.5'];
        yield 'array' => ['height[]=1'];
        yield 'above the maximum' => ['height=10001'];
        yield 'beyond the exact integers of JavaScript' => ['height=9007199254740993'];
        yield 'beyond the integer range' => ['height=99999999999999999999'];
    }
}

