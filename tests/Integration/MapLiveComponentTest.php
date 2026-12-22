<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Model\Coordinates;
use App\Model\DayMatcher;
use App\Model\GeolocatedObject;
use App\Model\MapConfig;
use App\Model\TimeRule;
use App\Model\TimeRuleContainer;
use App\Service\FrenchHolidayCalculator;
use App\Service\GeolocationSourceStatusStore;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapDefinitionConverter;
use App\Service\MapScheduleStateCalculator;
use App\Service\MapScheduleStateDescriber;
use App\Tests\Support\MapConfigBuilderFactory;
use App\Twig\Components\MapLive;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Integration tests for MapLive component time range behavior.
 *
 * These tests verify that MapLive correctly handles time ranges when determining
 * whether to show markers or the "no data" overlay.
 */
class MapLiveComponentTest extends TestCase
{
    use ClockSensitiveTrait;

    private FrenchHolidayCalculator $holidayCalculator;

    protected function setUp(): void
    {
        $this->holidayCalculator = new FrenchHolidayCalculator();
    }

    public function testTimeRuleContainerMatchesWeekdayWithinHours(): void
    {
        // Tuesday 10:00 - within weekday hours 08:00-18:00
        static::mockTime(new DateTimeImmutable('2025-06-10 10:00:00'));

        $container = $this->createWeekdayTimeRuleContainer();

        $this->assertTrue($container->matches(new DatePoint()));
    }

    public function testTimeRuleContainerDoesNotMatchWeekend(): void
    {
        // Saturday 10:00 - weekend, should be closed
        static::mockTime(new DateTimeImmutable('2025-06-14 10:00:00'));

        $container = $this->createWeekdayTimeRuleContainer();

        $this->assertFalse($container->matches(new DatePoint()));
    }

    public function testTimeRuleContainerMatchesBastilleDaySpecialHours(): void
    {
        // Bastille Day 11:00 - within special hours 10:00-14:00
        static::mockTime(new DateTimeImmutable('2025-07-14 11:00:00'));

        $container = $this->createHolidayTimeRuleContainer();

        $this->assertTrue($container->matches(new DatePoint()));
    }

    public function testTimeRuleContainerDoesNotMatchBastilleDayOutsideSpecialHours(): void
    {
        // Bastille Day 15:00 - outside special hours
        static::mockTime(new DateTimeImmutable('2025-07-14 15:00:00'));

        $container = $this->createHolidayTimeRuleContainer();

        $this->assertFalse($container->matches(new DatePoint()));
    }

    public function testTimeRuleContainerClosesOnLaborDay(): void
    {
        // Labor Day 2025 is Thursday, but french_holidays rule should close it
        static::mockTime(new DateTimeImmutable('2025-05-01 10:00:00'));

        $container = $this->createHolidayTimeRuleContainer();

        $this->assertFalse($container->matches(new DatePoint()));
    }

    public function testTimeRuleContainerMatchesRegularWeekday(): void
    {
        // Regular Tuesday (not a holiday) - should be open
        static::mockTime(new DateTimeImmutable('2025-06-10 10:00:00'));

        $container = $this->createHolidayTimeRuleContainer();

        $this->assertTrue($container->matches(new DatePoint()));
    }

    public function testTimeRuleContainerClosesOnEasterMonday(): void
    {
        // Easter Monday 2025 is April 21
        static::mockTime(new DateTimeImmutable('2025-04-21 10:00:00'));

        $container = $this->createHolidayTimeRuleContainer();

        $this->assertFalse($container->matches(new DatePoint()));
    }

    public function testTimeRuleContainerClosesOnChristmas(): void
    {
        // Christmas is always December 25
        static::mockTime(new DateTimeImmutable('2025-12-25 10:00:00'));

        $container = $this->createHolidayTimeRuleContainer();

        $this->assertFalse($container->matches(new DatePoint()));
    }

    public function testTimeRuleContainerClosesOnAscension(): void
    {
        // Ascension 2025 is May 29
        static::mockTime(new DateTimeImmutable('2025-05-29 10:00:00'));

        $container = $this->createHolidayTimeRuleContainer();

        $this->assertFalse($container->matches(new DatePoint()));
    }

    public function testEmptyTimeRuleContainerAlwaysMatches(): void
    {
        $container = new TimeRuleContainer($this->holidayCalculator);

        static::mockTime(new DateTimeImmutable('2025-12-25 03:00:00'));
        $this->assertTrue($container->matches(new DatePoint()));

        static::mockTime(new DateTimeImmutable('2025-06-14 23:59:00'));
        $this->assertTrue($container->matches(new DatePoint()));
    }

    public function testInfoWindowEscapesTheNameOfTheObject(): void
    {
        $mapConfigBuilder = MapConfigBuilderFactory::build(new JsonMapConfigurationSource([
            [
                'mapName' => 'fleet',
                'objects' => [['name' => '<img src=x onerror=alert(1)>', 'enable_sandbox' => true]],
            ],
        ]));
        $geolocatedObjectsPool = new ArrayAdapter();
        $mapLive = new MapLive(
            $mapConfigBuilder,
            new MapScheduleStateCalculator($mapConfigBuilder, new MapDefinitionConverter(), $this->holidayCalculator, $geolocatedObjectsPool),
            new MapScheduleStateDescriber(),
            new NullLogger(),
            $geolocatedObjectsPool,
            new GeolocationSourceStatusStore($geolocatedObjectsPool, new NullLogger(), new Clock()),
        );
        $mapLive->mapName = 'fleet';

        $mapLive->getMap();
        $mapLive->refreshMap();
        $markers = $mapLive->getMap()->toArray()['markers'];

        $this->assertCount(1, $markers);
        $this->assertSame('<h4>&lt;img src=x onerror=alert(1)&gt;</h4>', $markers[0]['infoWindow']['content']);
    }

    private function createWeekdayTimeRuleContainer(): TimeRuleContainer
    {
        return new TimeRuleContainer(
            $this->holidayCalculator,
            [
                TimeRule::fromStartTimeAndEndTime(
                    [
                        DayMatcher::fromString('Monday'),
                        DayMatcher::fromString('Tuesday'),
                        DayMatcher::fromString('Wednesday'),
                        DayMatcher::fromString('Thursday'),
                        DayMatcher::fromString('Friday'),
                    ],
                    '08:00',
                    '18:00'
                ),
                TimeRule::fromStartTimeAndEndTime(
                    [
                        DayMatcher::fromString('Saturday'),
                        DayMatcher::fromString('Sunday'),
                    ],
                    'closed'
                ),
            ],
        );
    }

    private function createHolidayTimeRuleContainer(): TimeRuleContainer
    {
        return new TimeRuleContainer(
            $this->holidayCalculator,
            [
                // Rule 1: Bastille Day open 10:00-14:00
                TimeRule::fromStartTimeAndEndTime(
                    [DayMatcher::fromString('bastille_day')],
                    '10:00',
                    '14:00'
                ),
                // Rule 2: All holidays closed
                TimeRule::fromStartTimeAndEndTime(
                    [DayMatcher::fromString('french_holidays')],
                    'closed'
                ),
                // Rule 3: Weekdays 08:00-18:00
                TimeRule::fromStartTimeAndEndTime(
                    [
                        DayMatcher::fromString('Monday'),
                        DayMatcher::fromString('Tuesday'),
                        DayMatcher::fromString('Wednesday'),
                        DayMatcher::fromString('Thursday'),
                        DayMatcher::fromString('Friday'),
                    ],
                    '08:00',
                    '18:00'
                ),
            ],
        );
    }
}
