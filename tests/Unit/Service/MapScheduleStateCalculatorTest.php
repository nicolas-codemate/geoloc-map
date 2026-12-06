<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\MapDefinition;
use App\Enum\ScheduleChangeDirection;
use App\Enum\ScheduleStateReason;
use App\Enum\TimeRuleMode;
use App\Service\FrenchHolidayCalculator;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Service\MapDefinitionConverter;
use App\Service\MapScheduleStateCalculator;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\HttpClient\MockHttpClient;

class MapScheduleStateCalculatorTest extends TestCase
{
    private const string MAP_NAME = 'fleet';

    private const array WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    private const array DATES_TO_COMPARE = [
        '2025-04-21',
        '2025-05-01',
        '2025-05-29',
        '2025-07-14',
        '2025-12-24',
        '2025-06-10',
        '2025-06-14',
        '2025-06-15',
    ];

    private const array TIMES_TO_COMPARE = ['00:00', '07:59', '08:00', '11:59', '12:00', '12:01', '13:59', '14:00', '17:59', '18:00', '18:01', '23:59'];

    private MapScheduleStateCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new MapScheduleStateCalculator(
            $this->buildMapConfigBuilder([]),
            new MapDefinitionConverter(),
            new FrenchHolidayCalculator(),
        );
    }

    public function testMapWithoutRuleIsOpenWithoutDecidingRuleNorChange(): void
    {
        $state = $this->calculator->calculate([], self::MAP_NAME, $this->at('2025-06-13 17:00'));

        $this->assertTrue($state->isOpen);
        $this->assertSame(ScheduleStateReason::NoTimeRule, $state->reason);
        $this->assertNull($state->decidingRulePosition);
        $this->assertNull($state->nextChange);
    }

    public function testMapClosedEveryDayHasNoChange(): void
    {
        $pivotTimeRanges = [['days' => [...self::WEEKDAYS, 'Saturday', 'Sunday'], 'startTime' => 'closed']];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-13 17:00'));

        $this->assertFalse($state->isOpen);
        $this->assertSame(ScheduleStateReason::DecidingTimeRule, $state->reason);
        $this->assertSame(0, $state->decidingRulePosition);
        $this->assertNull($state->nextChange);
    }

    public function testOpenMapClosesOneMinuteAfterTheLastOpenMinuteThenOpensOnMonday(): void
    {
        $pivotTimeRanges = [['days' => self::WEEKDAYS, 'startTime' => '08:00', 'endTime' => '18:00']];

        $stateOnFridayAfternoon = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-13 17:00'));

        $this->assertTrue($stateOnFridayAfternoon->isOpen);
        $this->assertSame(0, $stateOnFridayAfternoon->decidingRulePosition);
        $this->assertSame(ScheduleChangeDirection::Closing, $stateOnFridayAfternoon->nextChange?->direction);
        $this->assertEquals($this->at('2025-06-13 18:01'), $stateOnFridayAfternoon->nextChange->changeAt);

        $stateOnFridayEvening = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-13 18:01'));

        $this->assertFalse($stateOnFridayEvening->isOpen);
        $this->assertSame(ScheduleStateReason::DecidingTimeRule, $stateOnFridayEvening->reason);
        $this->assertSame(ScheduleChangeDirection::Opening, $stateOnFridayEvening->nextChange?->direction);
        $this->assertEquals($this->at('2025-06-16 08:00'), $stateOnFridayEvening->nextChange->changeAt);
    }

    public function testLunchBreakBetweenTwoSlotsOpensAtTheStartOfTheSecondSlot(): void
    {
        $pivotTimeRanges = [[
            'days' => self::WEEKDAYS,
            'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']],
        ]];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-10 12:30'));

        $this->assertFalse($state->isOpen);
        $this->assertSame(ScheduleChangeDirection::Opening, $state->nextChange?->direction);
        $this->assertEquals($this->at('2025-06-10 14:00'), $state->nextChange->changeAt);
    }

    public function testClosedHolidayIsSkippedWhenSearchingTheNextOpening(): void
    {
        $pivotTimeRanges = [
            ['days' => ['french_holidays'], 'startTime' => 'closed'],
            ['days' => self::WEEKDAYS, 'startTime' => '08:00', 'endTime' => '18:00'],
        ];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2026-05-13 19:00'));

        $this->assertFalse($state->isOpen);
        $this->assertSame(1, $state->decidingRulePosition);
        $this->assertSame(ScheduleChangeDirection::Opening, $state->nextChange?->direction);
        $this->assertEquals($this->at('2026-05-15 08:00'), $state->nextChange->changeAt);
    }

    public function testClosedMapWithNoApplicableRuleHasNoDecidingRule(): void
    {
        $pivotTimeRanges = [['days' => self::WEEKDAYS, 'startTime' => '08:00', 'endTime' => '18:00']];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-14 10:00'));

        $this->assertFalse($state->isOpen);
        $this->assertSame(ScheduleStateReason::NoApplicableTimeRule, $state->reason);
        $this->assertNull($state->decidingRulePosition);
        $this->assertEquals($this->at('2025-06-16 08:00'), $state->nextChange?->changeAt);
    }

    public function testNextChangeBeyondOneYearIsNotReported(): void
    {
        $pivotTimeRanges = [['days' => ['2027-01-15'], 'startTime' => '08:00', 'endTime' => '18:00']];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-13 17:00'));

        $this->assertFalse($state->isOpen);
        $this->assertNull($state->nextChange);
    }

    public function testNextChangeWithinOneYearIsReported(): void
    {
        $pivotTimeRanges = [['days' => ['2026-06-01'], 'startTime' => '08:00', 'endTime' => '18:00']];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-13 17:00'));

        $this->assertEquals($this->at('2026-06-01 08:00'), $state->nextChange?->changeAt);
    }

    public function testSkippedRuleKeepsTheNumberOfTheFollowingRules(): void
    {
        $pivotTimeRanges = [
            ['days' => ['not_a_day'], 'startTime' => 'closed'],
            ['days' => self::WEEKDAYS, 'startTime' => '08:00', 'endTime' => '18:00'],
        ];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-16 10:00'));

        $this->assertTrue($state->isOpen);
        $this->assertSame(1, $state->decidingRulePosition);
    }

    public function testEveryRuleSkippedMeansTheMapHasNoRule(): void
    {
        $state = $this->calculator->calculate([['days' => ['not_a_day'], 'startTime' => 'closed']], self::MAP_NAME, $this->at('2025-06-16 10:00'));

        $this->assertTrue($state->isOpen);
        $this->assertSame(ScheduleStateReason::NoTimeRule, $state->reason);
    }

    public function testLegacyOvernightSlotNeverOpensTheMapAndReportsNoChange(): void
    {
        $pivotTimeRanges = [['days' => self::WEEKDAYS, 'startTime' => '22:00', 'endTime' => '06:00']];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-06-16 23:00'));

        $this->assertFalse($state->isOpen);
        $this->assertNull($state->nextChange);
    }

    public function testChangeInsideTheDaylightSavingGapIsReportedAtTheShiftedTime(): void
    {
        $pivotTimeRanges = [['days' => ['Sunday'], 'startTime' => '02:30', 'endTime' => '10:00']];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-03-29 12:00'));

        $this->assertFalse($state->isOpen);
        $this->assertSame(ScheduleChangeDirection::Opening, $state->nextChange?->direction);
        $this->assertSame('2025-03-30 03:30', $state->nextChange->changeAt->format('Y-m-d H:i'));
    }

    public function testStateFromMapDefinitionEqualsStateFromItsPivotTimeRanges(): void
    {
        $mapDefinition = new MapDefinition(self::MAP_NAME, 48.8575, 2.3514, 12, 5000, null, $this->at('2025-01-01 00:00'));
        $mapDefinition->appendTimeRule(['french_holidays'], TimeRuleMode::ClosedAllDay, []);
        $mapDefinition->appendTimeRule(self::WEEKDAYS, TimeRuleMode::TimeSlots, [['startTime' => '08:00', 'endTime' => '18:00']]);
        $pivotTimeRanges = [
            ['days' => ['french_holidays'], 'startTime' => 'closed'],
            ['days' => self::WEEKDAYS, 'startTime' => '08:00', 'endTime' => '18:00'],
        ];
        $now = $this->at('2025-06-13 17:00');

        $this->assertEquals(
            $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $now),
            $this->calculator->calculateForMapDefinition($mapDefinition, $now),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function instantsToCompareProvider(): iterable
    {
        foreach (self::DATES_TO_COMPARE as $date) {
            foreach (self::TIMES_TO_COMPARE as $time) {
                yield "{$date} {$time}" => [$date, $time];
            }
        }
    }

    #[DataProvider('instantsToCompareProvider')]
    public function testStateIsTheOneOfThePublicPageAndTheNextChangeIsExact(string $date, string $time): void
    {
        $pivotTimeRanges = [
            ['days' => ['french_holidays'], 'startTime' => 'closed'],
            [
                'days' => self::WEEKDAYS,
                'timeSlots' => [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']],
            ],
            ['days' => ['Saturday'], 'startTime' => '09:00', 'endTime' => '12:00'],
        ];
        $publicPageTimeRangeContainer = $this->buildMapConfigBuilder([self::MAP_NAME => $pivotTimeRanges])
            ->buildMapConfig(self::MAP_NAME)
            ->timeRangeContainer;
        $now = $this->at("{$date} {$time}");

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $now);

        $this->assertSame($publicPageTimeRangeContainer->matches(DatePoint::createFromInterface($now)), $state->isOpen);
        $this->assertNotNull($state->nextChange);

        $changeAt = $state->nextChange->changeAt;
        $oneMinuteBeforeChange = DatePoint::createFromInterface($changeAt->modify('-1 minute'));
        $this->assertSame($state->isOpen, $publicPageTimeRangeContainer->matches($oneMinuteBeforeChange));
        $this->assertNotSame($state->isOpen, $publicPageTimeRangeContainer->matches(DatePoint::createFromInterface($changeAt)));
        $this->assertSame(
            $state->isOpen ? ScheduleChangeDirection::Closing : ScheduleChangeDirection::Opening,
            $state->nextChange->direction,
        );
    }

    /**
     * @param array<string, list<array<string, mixed>>> $pivotTimeRangesByMapName
     */
    private function buildMapConfigBuilder(array $pivotTimeRangesByMapName): MapConfigBuilder
    {
        $pivotMapConfigurations = [];
        foreach ($pivotTimeRangesByMapName as $mapName => $pivotTimeRanges) {
            $pivotMapConfigurations[] = ['mapName' => $mapName, 'time_ranges' => $pivotTimeRanges, 'objects' => []];
        }

        return new MapConfigBuilder(
            new JsonMapConfigurationSource($pivotMapConfigurations),
            new MockHttpClient(),
            new FrenchHolidayCalculator(),
            new NullLogger(),
        );
    }

    private function at(string $dateTime): DateTimeImmutable
    {
        return new DateTimeImmutable($dateTime, new DateTimeZone('Europe/Paris'));
    }
}
