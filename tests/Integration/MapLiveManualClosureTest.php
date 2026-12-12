<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\ManualClosure;
use App\Service\JsonMapConfigurationSource;
use App\Tests\Support\MapLiveBuildingTrait;
use App\Tests\Support\MutableMapConfigurationSource;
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

class MapLiveManualClosureTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use MapLiveBuildingTrait;

    private const string MAP_NAME = 'manual_closure_map';

    private const array WEEKDAYS_FROM_EIGHT_TO_SIX = ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'startTime' => '08:00', 'endTime' => '18:00'];

    private const string OPENING_AFTER_CLOSURE_CACHE_KEY_PREFIX = 'geoloc_opening_after_closure_';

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
        $this->assertTrue($mapLive->hasConfiguredCustomMessage());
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

    public function testOpeningAfterTheClosureIsSearchedOnceAndRememberedUntilTheClosureEnds(): void
    {
        $mapLive = $this->buildMapLiveOnMap([self::WEEKDAYS_FROM_EIGHT_TO_SIX]);
        $this->closeManually(new DateTimeImmutable('2025-06-14 10:00:00', new DateTimeZone('Europe/Paris')));

        $mapLive->getMap();
        $mapLive->refreshMap();

        $rememberedOpeningKeys = $this->findRememberedOpeningKeys();
        $this->assertCount(1, $rememberedOpeningKeys);
        $this->assertTrue($this->geolocatedObjectsPool->getItem($rememberedOpeningKeys[0])->isHit());

        $this->clock->sleep(22 * 3600);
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
     * @return list<string>
     */
    private function findRememberedOpeningKeys(): array
    {
        $this->assertInstanceOf(ArrayAdapter::class, $this->geolocatedObjectsPool);

        return array_values(array_filter(
            array_keys($this->geolocatedObjectsPool->getValues()),
            static fn (string $cacheKey): bool => str_starts_with($cacheKey, self::OPENING_AFTER_CLOSURE_CACHE_KEY_PREFIX),
        ));
    }

    private function closeManually(?DateTimeImmutable $reopensAt): void
    {
        $this->mapConfigurationSource->closeMapManually(self::MAP_NAME, new ManualClosure($this->clock->now(), $reopensAt));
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

        $this->mapConfigurationSource = new MutableMapConfigurationSource(new JsonMapConfigurationSource([$mapConfiguration]));
        $sourceHttpClient = new MockHttpClient(fn (string $method, string $url): MockResponse => $this->answerWithThePositionOfTheRequestedSource($url));

        return $this->buildMapLive($this->mapConfigurationSource, $sourceHttpClient, new NullLogger(), self::MAP_NAME);
    }
}
