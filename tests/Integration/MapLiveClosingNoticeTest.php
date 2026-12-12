<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\MapConfig;
use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Twig\Components\MapLive;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveClosingNoticeTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use MapLiveBuildingTrait;

    private const string MAP_NAME = 'closing_notice_map';

    private const array WEEKDAYS_FROM_EIGHT_TO_SIX = ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'];

    private ClockInterface $clock;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->useClearedGeolocatedObjectsPool();

        $this->clock = static::mockTime(new DateTimeImmutable('2025-06-14 10:00:00', new DateTimeZone('Europe/Paris')));
    }

    public function testFirstRenderOnASaturdayAnnouncesTheOpeningOnMonday(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);

        $mapLive->getMap();

        $this->assertSame('Carte fermée, réouverture lundi à 08:00', $mapLive->closingNotice);
        $this->assertFalse($mapLive->hasMarkers);
        $this->assertFalse($mapLive->isLoading);
    }

    public function testMapClosedEveryDayAnnouncesOnlyThatItIsClosed(): void
    {
        $mapLive = $this->buildMapLiveOnMap([['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], 'startTime' => 'closed']]);

        $mapLive->getMap();

        $this->assertSame('Carte fermée', $mapLive->closingNotice);
    }

    public function testOpenMapHasNoClosingNotice(): void
    {
        $this->clock->sleep(2 * 86400);
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);

        $this->openMapPage($mapLive);

        $this->assertNull($mapLive->closingNotice);
    }

    public function testRefreshSetsThenClearsTheClosingNoticeWhenTheMapOpens(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $mapLive->getMap();
        $this->assertSame('Carte fermée, réouverture lundi à 08:00', $mapLive->closingNotice);

        $this->clock->sleep(2 * 86400);
        $mapLive->refreshMap();

        $this->assertNull($mapLive->closingNotice);
        $this->assertTrue($mapLive->hasMarkers);
    }

    public function testRefreshSetsTheClosingNoticeWhenTheMapCloses(): void
    {
        $this->clock->sleep(2 * 86400);
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $this->openMapPage($mapLive);
        $this->assertNull($mapLive->closingNotice);

        $this->clock->sleep(8 * 3600 + 120);
        $mapLive->refreshMap();

        $this->assertSame('Carte fermée, réouverture mardi à 08:00', $mapLive->closingNotice);
        $this->assertFalse($mapLive->hasMarkers);
    }

    public function testCustomMessageIsConfiguredOnlyWhenItDiffersFromTheDefaultOne(): void
    {
        $mapLive = $this->buildMapLiveOnMap([]);

        $mapLive->customMessage = MapConfig::DEFAULT_CUSTOM_MESSAGE;
        $this->assertFalse($mapLive->hasConfiguredCustomMessage());

        $mapLive->customMessage = '  ';
        $this->assertFalse($mapLive->hasConfiguredCustomMessage());

        $mapLive->customMessage = 'Service temporairement indisponible';
        $this->assertTrue($mapLive->hasConfiguredCustomMessage());
    }

    /**
     * @param list<array<string, mixed>> $timeRanges
     */
    private function buildMapLiveOnMap(array $timeRanges): MapLive
    {
        $mapConfigurationSource = new JsonMapConfigurationSource([
            [
                'mapName' => self::MAP_NAME,
                'time_ranges' => $timeRanges,
                'objects' => [
                    ['name' => 'Delivery van', 'url' => self::FIRST_SOURCE_URL, 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
                ],
            ],
        ]);
        $sourceHttpClient = new MockHttpClient(fn (string $method, string $url): MockResponse => $this->answerWithThePositionOfTheRequestedSource($url));

        return $this->buildMapLive($mapConfigurationSource, $sourceHttpClient, new NullLogger(), self::MAP_NAME);
    }
}
