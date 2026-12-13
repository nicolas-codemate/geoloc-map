<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ScheduleChangeDirection;
use App\Model\MapConfig;
use App\Model\MapScheduleChange;
use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Twig\Components\MapLive;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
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

    private const array SATURDAY_FROM_EIGHT_TO_ONE_MINUTE_PAST_TEN = ['days' => ['Saturday'], 'startTime' => '08:00', 'endTime' => '10:01'];

    private const array SATURDAY_MORNING_THEN_AFTERNOON = ['days' => ['Saturday'], 'timeSlots' => [['startTime' => '08:00', 'endTime' => '10:01'], ['startTime' => '10:05', 'endTime' => '18:00']]];

    private const string NEXT_SCHEDULE_CHANGE_CACHE_KEY_PREFIX = 'geoloc_next_schedule_change_';

    private ClockInterface $clock;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->clock = static::mockTime(new DateTimeImmutable('2025-06-14 10:00:00', new DateTimeZone('Europe/Paris')));

        // The container pool expires entries on real time: this pool follows the mocked clock.
        $this->geolocatedObjectsPool = new ArrayAdapter(clock: $this->clock);
    }

    public function testFirstRenderOnASaturdayAnnouncesTheOpeningOnMonday(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);

        $mapLive->getMap();

        $this->assertSame('Carte fermée, réouverture lundi à 8h', $mapLive->closingNotice);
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
        $this->assertSame('Carte fermée, réouverture lundi à 8h', $mapLive->closingNotice);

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

        $this->assertSame('Carte fermée, réouverture mardi à 8h', $mapLive->closingNotice);
        $this->assertFalse($mapLive->hasMarkers);
    }

    public function testRefreshRemovesTheMarkersWhenTheMapLeavesItsTimeRules(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::SATURDAY_FROM_EIGHT_TO_ONE_MINUTE_PAST_TEN]);
        $this->openMapPage($mapLive);
        $this->assertSame(['Delivery van'], $this->getMarkerIds($mapLive));

        $this->clock->sleep(120);
        $mapLive->refreshMap();

        $this->assertSame([], $this->getMarkerIds($mapLive));
        $this->assertFalse($mapLive->hasMarkers);
        $this->assertNotNull($mapLive->closingNotice);
    }

    public function testRefreshPutsTheMarkersBackWhenTheMapReopens(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::SATURDAY_MORNING_THEN_AFTERNOON]);
        $this->openMapPage($mapLive);

        $this->clock->sleep(120);
        $mapLive->refreshMap();
        $this->assertSame([], $this->getMarkerIds($mapLive));

        $this->clock->sleep(300);
        $mapLive->refreshMap();

        $this->assertSame(['Delivery van'], $this->getMarkerIds($mapLive));
        $this->assertTrue($mapLive->hasMarkers);
        $this->assertNull($mapLive->closingNotice);
    }

    public function testRefreshReusesTheNextOpeningFoundByAnEarlierRefresh(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $mapLive->getMap();
        $this->assertSame('Carte fermée, réouverture lundi à 8h', $mapLive->closingNotice);

        $mondayAtNine = new DateTimeImmutable('2025-06-16 09:00:00', new DateTimeZone('Europe/Paris'));
        $this->replaceTheOnlyRememberedNextOpening(new MapScheduleChange($mondayAtNine, ScheduleChangeDirection::Opening));
        $mapLive->refreshMap();

        $this->assertSame('Carte fermée, réouverture lundi à 9h', $mapLive->closingNotice);
    }

    public function testRememberedNextOpeningIsDescribedFromTheCurrentTime(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $mapLive->getMap();
        $this->assertSame('Carte fermée, réouverture lundi à 8h', $mapLive->closingNotice);

        $this->clock->sleep(43 * 3600);
        $mapLive->refreshMap();
        $this->assertSame("Carte fermée, réouverture aujourd'hui à 8h", $mapLive->closingNotice);

        $this->clock->sleep(3 * 3600);
        $mapLive->refreshMap();
        $this->assertNull($mapLive->closingNotice);
    }

    public function testChangedTimeRulesAreSearchedAgain(): void
    {
        $mapLiveOnTheFirstRules = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $mapLiveOnTheFirstRules->getMap();
        $this->assertSame('Carte fermée, réouverture lundi à 8h', $mapLiveOnTheFirstRules->closingNotice);

        $mapLiveOnTheChangedRules = $this->buildMapLiveOnMap([['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '09:30', 'endTime' => '18:00']]);
        $mapLiveOnTheChangedRules->getMap();

        $this->assertSame('Carte fermée, réouverture lundi à 9h30', $mapLiveOnTheChangedRules->closingNotice);
    }

    public function testCustomMessageIsNotConfiguredWhenNoneWasEntered(): void
    {
        $mapLive = $this->buildMapLiveOnMap([]);

        $mapLive->getMap();

        $this->assertFalse($mapLive->hasConfiguredCustomMessage);
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $mapLive->customMessage);
    }

    public function testCustomMessageEqualToTheDefaultOneIsConfiguredWhenItWasEntered(): void
    {
        $mapLive = $this->buildMapLiveOnMap([], MapConfig::DEFAULT_CUSTOM_MESSAGE);

        $mapLive->getMap();

        $this->assertTrue($mapLive->hasConfiguredCustomMessage);
        $this->assertSame(MapConfig::DEFAULT_CUSTOM_MESSAGE, $mapLive->customMessage);
    }

    public function testBlankCustomMessageIsNotConfigured(): void
    {
        $mapLive = $this->buildMapLiveOnMap([], '  ');

        $mapLive->getMap();

        $this->assertFalse($mapLive->hasConfiguredCustomMessage);
    }

    public function testCustomMessageEnteredIsConfigured(): void
    {
        $mapLive = $this->buildMapLiveOnMap([], 'Service temporairement indisponible');

        $mapLive->getMap();

        $this->assertTrue($mapLive->hasConfiguredCustomMessage);
        $this->assertSame('Service temporairement indisponible', $mapLive->customMessage);
    }

    private function replaceTheOnlyRememberedNextOpening(MapScheduleChange $replacingNextOpening): void
    {
        $this->assertInstanceOf(ArrayAdapter::class, $this->geolocatedObjectsPool);
        $nextOpeningCacheKeys = array_values(array_filter(
            array_keys($this->geolocatedObjectsPool->getValues()),
            static fn (string $cacheKey): bool => str_starts_with($cacheKey, self::NEXT_SCHEDULE_CHANGE_CACHE_KEY_PREFIX),
        ));
        $this->assertCount(1, $nextOpeningCacheKeys);

        $nextOpeningItem = $this->geolocatedObjectsPool->getItem($nextOpeningCacheKeys[0]);
        $this->geolocatedObjectsPool->save($nextOpeningItem
            ->set([
                'searchedAtTimestamp' => $this->clock->now()->getTimestamp(),
                'validUntilTimestamp' => $replacingNextOpening->changeAt->getTimestamp(),
                'nextChangeTimestamp' => $replacingNextOpening->changeAt->getTimestamp(),
                'nextChangeDirection' => $replacingNextOpening->direction,
            ])
            ->expiresAt($replacingNextOpening->changeAt));
    }

    /**
     * @param list<array<string, mixed>> $timeRanges
     */
    private function buildMapLiveOnMap(array $timeRanges, ?string $customMessage = null): MapLive
    {
        $mapConfiguration = [
            'mapName' => self::MAP_NAME,
            'time_ranges' => $timeRanges,
            'objects' => [
                ['name' => 'Delivery van', 'url' => self::FIRST_SOURCE_URL, 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
        ];
        if (null !== $customMessage) {
            $mapConfiguration['custom_message'] = $customMessage;
        }

        $mapConfigurationSource = new JsonMapConfigurationSource([$mapConfiguration]);
        $sourceHttpClient = new MockHttpClient(fn (string $method, string $url): MockResponse => $this->answerWithThePositionOfTheRequestedSource($url));

        return $this->buildMapLive($mapConfigurationSource, $sourceHttpClient, new NullLogger(), self::MAP_NAME);
    }
}
