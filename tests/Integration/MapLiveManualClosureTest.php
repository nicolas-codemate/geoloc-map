<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\ManualClosure;
use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Tests\Support\MutableMapConfigurationSource;
use App\Twig\Components\MapLive;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class MapLiveManualClosureTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use MapLiveBuildingTrait;

    private const string MAP_NAME = 'manual_closure_map';

    private const array WEEKDAYS_FROM_EIGHT_TO_SIX = ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'];

    private const string NEXT_SCHEDULE_CHANGE_CACHE_KEY_PREFIX = 'geoloc_next_schedule_change_';

    private ClockInterface $clock;

    private MutableMapConfigurationSource $mapConfigurationSource;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->clock = static::mockTime(new DateTimeImmutable('2025-06-13 12:00:00', new DateTimeZone('Europe/Paris')));
        $this->geolocatedObjectsPool = new ArrayAdapter(clock: $this->clock);
    }

    public function testMapOpenByItsRulesAndClosedByHandShowsTheClosedPageWithoutMarkers(): void
    {
        $mapLive = $this->buildMapLiveOnMap(self::WEEKDAYS_FROM_EIGHT_TO_SIX, 'Travaux en cours');
        $this->closeManually(null);

        $this->openMapPage($mapLive);

        $this->assertSame('Carte fermée', $mapLive->closingNotice);
        $this->assertFalse($mapLive->hasMarkers);
        $this->assertFalse($mapLive->isLoading);
        $this->assertSame([], $this->getMarkerIds($mapLive));
        $this->assertSame('Travaux en cours', $mapLive->customMessage);
        $this->assertTrue($mapLive->hasConfiguredCustomMessage);
    }

    public function testManualClosureWithAnEndAnnouncesTheEndWhenTheRulesAreOpenThen(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $this->closeManually(new DateTimeImmutable('2025-06-16 08:00:00', new DateTimeZone('Europe/Paris')));

        $mapLive->getMap();

        $this->assertSame('Carte fermée, réouverture lundi à 8h', $mapLive->closingNotice);
    }

    public function testManualClosureEndingWhileTheRulesAreClosedAnnouncesTheNextOpeningOfTheRules(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $this->closeManually(new DateTimeImmutable('2025-06-14 10:00:00', new DateTimeZone('Europe/Paris')));

        $mapLive->getMap();

        $this->assertSame('Carte fermée, réouverture lundi à 8h', $mapLive->closingNotice);
    }

    public function testOpeningAfterTheClosureIsSearchedOnceAndRememberedUntilThatOpening(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $this->closeManually(new DateTimeImmutable('2025-06-14 10:00:00', new DateTimeZone('Europe/Paris')));

        $mapLive->getMap();
        $mapLive->refreshMap();

        $rememberedOpeningKeys = $this->findRememberedOpeningKeys();
        $this->assertCount(1, $rememberedOpeningKeys);
        $this->assertTrue($this->geolocatedObjectsPool->getItem($rememberedOpeningKeys[0])->isHit());

        $this->clock->sleep(68 * 3600);
        $this->assertFalse($this->geolocatedObjectsPool->getItem($rememberedOpeningKeys[0])->isHit());
    }

    public function testRulesApplyAgainOnceTheManualClosureEnded(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $this->closeManually(new DateTimeImmutable('2025-06-13 14:00:00', new DateTimeZone('Europe/Paris')));
        $this->openMapPage($mapLive);
        $this->assertSame("Carte fermée, réouverture aujourd'hui à 14h", $mapLive->closingNotice);

        $this->clock->sleep(2 * 3600);
        $mapLive->refreshMap();

        $this->assertNull($mapLive->closingNotice);
        $this->assertTrue($mapLive->hasMarkers);
    }

    public function testExpiredManualClosureIsIgnored(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $this->closeManually(new DateTimeImmutable('2025-06-13 11:00:00', new DateTimeZone('Europe/Paris')));

        $this->openMapPage($mapLive);

        $this->assertNull($mapLive->closingNotice);
        $this->assertTrue($mapLive->hasMarkers);
    }

    public function testMapWithoutManualClosureFollowsItsRules(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);

        $this->openMapPage($mapLive);

        $this->assertNull($mapLive->closingNotice);
        $this->assertTrue($mapLive->hasMarkers);
    }

    /**
     * 25/10/2026, the clocks go back at 3h. 01:00 the administration sees the map open until 2h15, 01:05 the map is
     * closed by hand until the first 2h30, 01:06 a visitor opens the public page.
     */
    public function testClosingSeenByTheAdministrationIsNotTheOpeningAfterAClosureEndingInTheRepeatedHour(): void
    {
        $sundayFromHalfPastMidnightToQuarterPastTwo = ['days' => ['Sunday'], 'startTime' => '00:30', 'endTime' => '02:15'];
        $mapLive = $this->buildMapLiveOnMap([$sundayFromHalfPastMidnightToQuarterPastTwo]);
        $this->moveClockTo('2026-10-25 01:00:00');
        $mapConfigBuilder = MapConfigBuilderFactory::build($this->mapConfigurationSource);
        $administrationState = $this->buildMapScheduleStateCalculator($mapConfigBuilder)->calculate(
            self::MAP_NAME,
            $mapConfigBuilder->buildTimeRuleContainer([$sundayFromHalfPastMidnightToQuarterPastTwo], self::MAP_NAME),
            null,
            $this->clock->now(),
        );
        $this->assertTrue($administrationState->isOpen);

        $this->clock->sleep(300);
        $this->closeManually(new DateTimeImmutable('2026-10-25T02:30:00+02:00'));
        $this->clock->sleep(60);
        $mapLive->getMap();

        $this->assertSame("Carte fermée, réouverture aujourd'hui à 2h", $mapLive->closingNotice);
    }

    /**
     * 25/10/2026, the clocks go back at 3h. 01:00 the public page finds the opening at the first 2h, 01:05 the map is
     * closed by hand until the first 2h15, after that opening.
     */
    public function testOpeningRememberedBeforeTheRepeatedHourIsNotAnsweredAfterIt(): void
    {
        $mapLive = $this->buildMapLiveOnMap([['days' => ['Sunday'], 'timeSlots' => [['startTime' => '02:00', 'endTime' => '02:09'], ['startTime' => '02:30', 'endTime' => '02:59']]]]);
        $this->moveClockTo('2026-10-25 01:00:00');
        $mapLive->getMap();
        $this->assertSame("Carte fermée, réouverture aujourd'hui à 2h", $mapLive->closingNotice);

        $this->clock->sleep(300);
        $this->closeManually(new DateTimeImmutable('2026-10-25T02:15:00+02:00'));
        $this->clock->sleep(60);
        $mapLive->refreshMap();

        $this->assertSame("Carte fermée, réouverture aujourd'hui à 2h30", $mapLive->closingNotice);
    }

    /**
     * Friday 19:00, two maps with the same rules: one is closed by hand until Wednesday 7h, the other by its rules.
     */
    public function testTwoMapsWithTheSameRulesEachRememberTheirNextOpening(): void
    {
        $this->moveClockTo('2025-06-13 19:00:00');
        $this->mapConfigurationSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([
            ['mapName' => self::MAP_NAME, 'time_ranges' => [self::WEEKDAYS_FROM_EIGHT_TO_SIX], 'objects' => []],
            ['mapName' => 'map_closed_by_its_rules', 'time_ranges' => [self::WEEKDAYS_FROM_EIGHT_TO_SIX], 'objects' => []],
        ]));
        $this->closeManually(new DateTimeImmutable('2025-06-18 07:00:00', new DateTimeZone('Europe/Paris')));
        $mapClosedByHand = $this->buildMapLive($this->mapConfigurationSource, new MockHttpClient(), new NullLogger(), self::MAP_NAME);
        $mapClosedByItsRules = $this->buildMapLive($this->mapConfigurationSource, new MockHttpClient(), new NullLogger(), 'map_closed_by_its_rules');

        $mapClosedByHand->getMap();
        $mapClosedByItsRules->getMap();

        $this->assertSame('Carte fermée, réouverture mercredi à 8h', $mapClosedByHand->closingNotice);
        $this->assertSame('Carte fermée, réouverture lundi à 8h', $mapClosedByItsRules->closingNotice);
        $this->assertCount(2, $this->findRememberedOpeningKeys());
    }

    /**
     * @return list<string>
     */
    private function findRememberedOpeningKeys(): array
    {
        $this->assertInstanceOf(ArrayAdapter::class, $this->geolocatedObjectsPool);

        return array_values(array_filter(
            array_keys($this->geolocatedObjectsPool->getValues()),
            static fn (string $cacheKey): bool => str_starts_with($cacheKey, self::NEXT_SCHEDULE_CHANGE_CACHE_KEY_PREFIX),
        ));
    }

    private function moveClockTo(string $parisDateTime): void
    {
        $this->assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify($parisDateTime);
    }

    private function closeManually(?DateTimeImmutable $reopensAt): void
    {
        $this->mapConfigurationSource->closeMapManually(self::MAP_NAME, new ManualClosure($this->clock->now(), $reopensAt));
    }

    /**
     * @param list<array<string, mixed>> $timeRules
     */
    private function buildMapLiveOnMap(array $timeRules, ?string $customMessage = null): MapLive
    {
        $mapConfiguration = [
            'mapName' => self::MAP_NAME,
            'time_ranges' => $timeRules,
            'objects' => [
                ['name' => 'Delivery van', 'url' => self::FIRST_SOURCE_URL, 'latitude_json_path' => 'lat', 'longitude_json_path' => 'lng'],
            ],
        ];
        if (null !== $customMessage) {
            $mapConfiguration['custom_message'] = $customMessage;
        }

        $this->mapConfigurationSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([$mapConfiguration]));
        $sourceHttpClient = new MockHttpClient(fn (string $method, string $url): MockResponse => $this->answerWithThePositionOfTheRequestedSource($url));

        return $this->buildMapLive($this->mapConfigurationSource, $sourceHttpClient, new NullLogger(), self::MAP_NAME);
    }
}
