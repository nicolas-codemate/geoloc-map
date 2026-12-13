<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Model\MapConfig;
use App\Tests\Support\LivePropsExtractionTrait;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Functional tests for custom message display.
 *
 * Tests verify that the correct message is configured when:
 * - Outside of configured time ranges: the closing notice, then the custom message when one is configured
 * - No geolocation data is available
 *
 * Note: the first render of the LiveComponent calls no source. A map closed by its time rules
 * or without object gets its final props (isLoading=false, hasMarkers=false) at once; any other
 * map keeps (isLoading=true, hasMarkers=false) until the first refreshMap. We test the props
 * serialized in data-live-props-value attribute.
 */
class CustomMessageTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use LivePropsExtractionTrait;

    public function testDefaultMessageWhenAlwaysClosed(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_always_closed');

        self::assertResponseIsSuccessful();

        $props = $this->extractLiveProps($crawler);

        $this->assertFalse($props['hasMarkers'], 'hasMarkers should be false when always closed');
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $props['customMessage']);
        $this->assertSame('Carte fermée', $props['closingNotice']);
        self::assertSelectorTextContains('.map-overlay', 'Carte fermée');
        self::assertSelectorTextNotContains('.map-overlay', MapConfig::DEFAULT_CUSTOM_MESSAGE);
        self::assertSelectorTextNotContains('.map-overlay', 'Chargement en cours');
    }

    public function testCustomMessageWhenOutsideTimeRangesOnWeekend(): void
    {
        // Mock time to be on a Saturday (outside weekday hours)
        static::mockTime(new DateTimeImmutable('2025-06-14 10:00:00'));

        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_custom_message');

        self::assertResponseIsSuccessful();

        $props = $this->extractLiveProps($crawler);

        $this->assertFalse($props['hasMarkers'], 'hasMarkers should be false on weekend');
        $this->assertSame('Service temporairement indisponible', $props['customMessage']);
        $this->assertSame('Carte fermée, réouverture lundi à 8h', $props['closingNotice']);
        self::assertSelectorTextContains('.map-overlay', 'Carte fermée, réouverture lundi à 8h');
        self::assertSelectorTextContains('.map-overlay', 'Service temporairement indisponible');
        self::assertSelectorTextNotContains('.map-overlay', 'Chargement en cours');
    }

    public function testCustomMessageWhenOutsideBusinessHours(): void
    {
        // Mock time to be on a weekday but outside business hours (before 08:00)
        static::mockTime(new DateTimeImmutable('2025-06-10 06:00:00'));

        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_custom_message');

        self::assertResponseIsSuccessful();

        $props = $this->extractLiveProps($crawler);

        $this->assertFalse($props['hasMarkers'], 'hasMarkers should be false before business hours');
        $this->assertSame('Service temporairement indisponible', $props['customMessage']);
        $this->assertSame("Carte fermée, réouverture aujourd'hui à 8h", $props['closingNotice']);
    }

    public function testCustomMessageWhenNoObjects(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_no_objects');

        self::assertResponseIsSuccessful();

        $props = $this->extractLiveProps($crawler);

        $this->assertFalse($props['hasMarkers'], 'hasMarkers should be false when no objects');
        $this->assertSame('Aucun véhicule disponible', $props['customMessage']);
        $this->assertNull($props['closingNotice']);
        self::assertSelectorTextContains('.map-overlay', 'Aucun véhicule disponible');
        self::assertSelectorTextNotContains('.map-overlay', 'Carte fermée');
    }

    public function testHasNoMarkerBeforeTheFirstRefreshDuringBusinessHours(): void
    {
        // Mock time to be during business hours
        static::mockTime(new DateTimeImmutable('2025-06-10 10:00:00'));

        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_custom_message');

        self::assertResponseIsSuccessful();

        $props = $this->extractLiveProps($crawler);

        // The first render waits for the first refresh: no marker is known yet
        $this->assertFalse($props['hasMarkers'], 'hasMarkers should be false before the first refresh');
        $this->assertTrue($props['isLoading']);
        $this->assertNull($props['closingNotice']);
        // Custom message is still set but won't be displayed
        $this->assertSame('Service temporairement indisponible', $props['customMessage']);
    }

    public function testDefaultMessageUsedWhenCustomMessageNotConfigured(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/test_map_weekdays');

        self::assertResponseIsSuccessful();

        $props = $this->extractLiveProps($crawler);

        // Default message should be used when custom_message is not in config
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $props['customMessage']);
    }
}
