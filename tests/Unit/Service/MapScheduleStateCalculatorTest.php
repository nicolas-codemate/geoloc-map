<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\MapDefinition;
use App\Enum\MapOpeningState;
use App\Enum\ScheduleChangeDirection;
use App\Enum\ScheduleStateReason;
use App\Enum\TimeRuleMode;
use App\Model\DaySchedule;
use App\Model\TimeRangeContainer;
use App\Model\WallClockInterval;
use App\Service\FrenchHolidayCalculator;
use App\Service\JsonMapConfigurationSource;
use App\Service\MapConfigBuilder;
use App\Service\MapDefinitionConverter;
use App\Service\MapScheduleStateCalculator;
use App\Service\PivotMapConfigurationValidator;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Validator\Validation;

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
            new NullAdapter(),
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

    public function testAdministrationStateReusesTheRememberedNextChange(): void
    {
        $pivotTimeRanges = [['days' => self::WEEKDAYS, 'startTime' => '08:00', 'endTime' => '18:00']];
        $rememberingPool = new ArrayAdapter(clock: new MockClock('2025-06-13 18:30', 'Europe/Paris'));
        $rememberingCalculator = new MapScheduleStateCalculator(
            $this->buildMapConfigBuilder([self::MAP_NAME => $pivotTimeRanges]),
            new MapDefinitionConverter(),
            new FrenchHolidayCalculator(),
            $rememberingPool,
        );
        $now = $this->at('2025-06-13 18:30');

        $searchedNextChange = $rememberingCalculator->calculate($pivotTimeRanges, self::MAP_NAME, $now)->nextChange;
        $this->assertEquals($this->at('2025-06-16 08:00'), $searchedNextChange?->changeAt);

        $rememberedKeys = array_keys($rememberingPool->getValues());
        $this->assertCount(1, $rememberedKeys);
        $mondayAtNine = $this->at('2025-06-16 09:00');
        $rememberingPool->save(
            $rememberingPool->getItem($rememberedKeys[0])
                ->set([
                    'searchedAtTimestamp' => $now->getTimestamp(),
                    'validUntilTimestamp' => $mondayAtNine->getTimestamp(),
                    'nextChangeTimestamp' => $mondayAtNine->getTimestamp(),
                    'nextChangeDirection' => ScheduleChangeDirection::Opening,
                ])
                ->expiresAt($mondayAtNine)
        );

        $administrationNextChange = $rememberingCalculator->calculate($pivotTimeRanges, self::MAP_NAME, $now)->nextChange;
        $publicPageNextChange = $rememberingCalculator->calculateNextChange(self::MAP_NAME, $this->buildTimeRangeContainer($pivotTimeRanges), $now);

        $this->assertEquals($mondayAtNine, $administrationNextChange?->changeAt);
        $this->assertEquals($mondayAtNine, $publicPageNextChange?->changeAt);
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

    public function testNextChangeOfAClosedWeekendIsTheOpeningOnMonday(): void
    {
        $timeRangeContainer = $this->buildTimeRangeContainer([['days' => self::WEEKDAYS, 'startTime' => '08:00', 'endTime' => '18:00']]);

        $nextChange = $this->calculator->calculateNextChange(self::MAP_NAME, $timeRangeContainer, $this->at('2025-06-14 10:00'));

        $this->assertSame(ScheduleChangeDirection::Opening, $nextChange?->direction);
        $this->assertEquals($this->at('2025-06-16 08:00'), $nextChange->changeAt);
    }

    public function testNextChangeOfAMapClosedEveryDayIsNull(): void
    {
        $timeRangeContainer = $this->buildTimeRangeContainer([['days' => [...self::WEEKDAYS, 'Saturday', 'Sunday'], 'startTime' => 'closed']]);

        $nextChange = $this->calculator->calculateNextChange(self::MAP_NAME, $timeRangeContainer, $this->at('2025-06-14 10:00'));

        $this->assertNull($nextChange);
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

    public function testChangeInsideTheDaylightSavingGapIsReportedWhenTheClocksJump(): void
    {
        $pivotTimeRanges = [['days' => ['Sunday'], 'startTime' => '02:30', 'endTime' => '10:00']];

        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $this->at('2025-03-29 12:00'));

        $this->assertFalse($state->isOpen);
        $this->assertSame(ScheduleChangeDirection::Opening, $state->nextChange?->direction);
        $this->assertSame('2025-03-30T03:00:00+02:00', $state->nextChange->changeAt->format(DateTimeInterface::ATOM));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, DateTimeImmutable, ScheduleChangeDirection, string}>
     */
    public static function nextChangeAtTheFirstFlipOfThePublicPageProvider(): iterable
    {
        $paris = new DateTimeZone('Europe/Paris');
        $mondayFrom = static fn (string $startTime, string $endTime): array => [['days' => ['Monday'], 'startTime' => $startTime, 'endTime' => $endTime]];
        $sundayFrom = static fn (string $startTime, string $endTime): array => [['days' => ['Sunday'], 'startTime' => $startTime, 'endTime' => $endTime]];

        yield 'imported end 24:00, before the opening' => [
            $mondayFrom('08:00', '24:00'), new DateTimeImmutable('2025-06-16 07:00', $paris), ScheduleChangeDirection::Opening, '2025-06-16T08:00:00+02:00',
        ];
        yield 'imported end 18h00 closes after 18:59' => [
            $mondayFrom('08:00', '18h00'), new DateTimeImmutable('2025-06-16 09:00', $paris), ScheduleChangeDirection::Closing, '2025-06-16T19:00:00+02:00',
        ];
        yield 'imported bounds with seconds open one minute late' => [
            $mondayFrom('08:00:00', '18:00:00'), new DateTimeImmutable('2025-06-16 07:00', $paris), ScheduleChangeDirection::Opening, '2025-06-16T08:01:00+02:00',
        ];
        yield 'imported bounds with seconds close one minute late' => [
            $mondayFrom('08:00:00', '18:00:00'), new DateTimeImmutable('2025-06-16 09:00', $paris), ScheduleChangeDirection::Closing, '2025-06-16T18:01:00+02:00',
        ];
        yield 'closing inside the spring gap happens when the clocks jump' => [
            $sundayFrom('00:30', '02:15'), new DateTimeImmutable('2026-03-29 01:00', $paris), ScheduleChangeDirection::Closing, '2026-03-29T03:00:00+02:00',
        ];
        yield 'opening on the second pass of the repeated autumn hour' => [
            $sundayFrom('02:00', '02:30'), new DateTimeImmutable('2026-10-25T00:45:00Z')->setTimezone($paris), ScheduleChangeDirection::Opening, '2026-10-25T02:00:00+01:00',
        ];
        yield 'closing on the second pass of the repeated autumn hour' => [
            $sundayFrom('02:00', '02:30'), new DateTimeImmutable('2026-10-25T01:10:00Z')->setTimezone($paris), ScheduleChangeDirection::Closing, '2026-10-25T02:31:00+01:00',
        ];
        yield 'instant with a fixed offset uses the clock changes of the server zone' => [
            [['days' => ['Saturday', 'Sunday'], 'startTime' => '08:00', 'endTime' => '18:00']],
            new DateTimeImmutable('2026-03-28T19:00:00+01:00'),
            ScheduleChangeDirection::Opening,
            '2026-03-29T08:00:00+02:00',
        ];
    }

    /**
     * @param list<array<string, mixed>> $pivotTimeRanges
     */
    #[DataProvider('nextChangeAtTheFirstFlipOfThePublicPageProvider')]
    public function testNextChangeIsTheFirstInstantWhereThePublicPageFlips(
        array $pivotTimeRanges,
        DateTimeImmutable $now,
        ScheduleChangeDirection $expectedDirection,
        string $expectedChangeAt,
    ): void {
        $state = $this->calculator->calculate($pivotTimeRanges, self::MAP_NAME, $now);

        $this->assertSame($expectedDirection, $state->nextChange?->direction);
        $this->assertSame($expectedChangeAt, $state->nextChange->changeAt->format(DateTimeInterface::ATOM));
    }

    public function testOpenStateOfAMapDefinitionIsTheStateOfItsRulesAtThisMoment(): void
    {
        $mapDefinition = new MapDefinition(self::MAP_NAME, 48.8575, 2.3514, 12, 5000, 600, null, $this->at('2025-01-01 00:00'));
        $mapDefinition->appendTimeRule(['french_holidays'], TimeRuleMode::ClosedAllDay, []);
        $mapDefinition->appendTimeRule(self::WEEKDAYS, TimeRuleMode::TimeSlots, [['startTime' => '08:00', 'endTime' => '18:00']]);

        $this->assertSame(MapOpeningState::OpenByTimeRules, $this->calculator->determineOpeningStateForMapDefinition($mapDefinition, $this->at('2025-06-13 18:00')));
        $this->assertSame(MapOpeningState::ClosedByTimeRules, $this->calculator->determineOpeningStateForMapDefinition($mapDefinition, $this->at('2025-06-13 18:01')));
        $this->assertSame(MapOpeningState::ClosedByTimeRules, $this->calculator->determineOpeningStateForMapDefinition($mapDefinition, $this->at('2025-07-14 10:00')));
    }

    public function testActiveManualClosureComesBeforeTheTimeRules(): void
    {
        $mapDefinition = $this->buildWeekdaysMapDefinition();
        $mapDefinition->closeManually($this->at('2025-06-13 09:00'), $this->at('2025-06-13 17:00'));
        $now = $this->at('2025-06-13 12:00');

        $state = $this->calculator->calculateForMapDefinition($mapDefinition, $now);

        $this->assertSame(MapOpeningState::ClosedManually, $this->calculator->determineOpeningStateForMapDefinition($mapDefinition, $now));
        $this->assertFalse($state->isOpen);
        $this->assertSame(ScheduleStateReason::ManualClosure, $state->reason);
        $this->assertNull($state->decidingRulePosition);
        $this->assertNull($state->nextChange);
        $this->assertEquals($mapDefinition->getManualClosure(), $state->manualClosure);
    }

    public function testManualClosureWithoutEndStaysActive(): void
    {
        $mapDefinition = $this->buildWeekdaysMapDefinition();
        $mapDefinition->closeManually($this->at('2025-06-13 09:00'), null);

        $this->assertSame(MapOpeningState::ClosedManually, $this->calculator->determineOpeningStateForMapDefinition($mapDefinition, $this->at('2026-01-05 10:00')));
    }

    public function testRulesApplyAgainFromTheEndOfTheManualClosure(): void
    {
        $mapDefinition = $this->buildWeekdaysMapDefinition();
        $mapDefinition->closeManually($this->at('2025-06-13 09:00'), $this->at('2025-06-13 17:00'));

        $this->assertSame(MapOpeningState::ClosedManually, $this->calculator->determineOpeningStateForMapDefinition($mapDefinition, $this->at('2025-06-13 16:59')));
        $this->assertSame(MapOpeningState::OpenByTimeRules, $this->calculator->determineOpeningStateForMapDefinition($mapDefinition, $this->at('2025-06-13 17:00')));
        $this->assertSame(ScheduleStateReason::DecidingTimeRule, $this->calculator->calculateForMapDefinition($mapDefinition, $this->at('2025-06-13 17:00'))->reason);
    }

    public function testReopenedMapFollowsItsRulesAgain(): void
    {
        $mapDefinition = $this->buildWeekdaysMapDefinition();
        $mapDefinition->closeManually($this->at('2025-06-13 09:00'), null);
        $mapDefinition->reopenManually();

        $this->assertSame(MapOpeningState::OpenByTimeRules, $this->calculator->determineOpeningStateForMapDefinition($mapDefinition, $this->at('2025-06-13 12:00')));
    }

    private function buildWeekdaysMapDefinition(): MapDefinition
    {
        $mapDefinition = new MapDefinition(self::MAP_NAME, 48.8575, 2.3514, 12, 5000, 600, null, $this->at('2025-01-01 00:00'));
        $mapDefinition->appendTimeRule(self::WEEKDAYS, TimeRuleMode::TimeSlots, [['startTime' => '08:00', 'endTime' => '18:00']]);

        return $mapDefinition;
    }

    public function testStateFromMapDefinitionEqualsStateFromItsPivotTimeRanges(): void
    {
        $mapDefinition = new MapDefinition(self::MAP_NAME, 48.8575, 2.3514, 12, 5000, 600, null, $this->at('2025-01-01 00:00'));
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
     * @return iterable<string, array{list<array{list<string>, TimeRuleMode, list<array{startTime: string, endTime: string}>}>}>
     */
    public static function ruleSetsOfTheDaySchedulesProvider(): iterable
    {
        yield 'weekdays with a lunch break, Saturday morning and closed holidays' => [[
            [['french_holidays'], TimeRuleMode::ClosedAllDay, []],
            [self::WEEKDAYS, TimeRuleMode::TimeSlots, [['startTime' => '08:00', 'endTime' => '12:00'], ['startTime' => '14:00', 'endTime' => '18:00']]],
            [['Saturday'], TimeRuleMode::TimeSlots, [['startTime' => '09:00', 'endTime' => '12:00']]],
        ]];
        yield 'open all day' => [[
            [['Monday', 'Tuesday', 'Wednesday'], TimeRuleMode::OpenAllDay, []],
        ]];
        yield 'no rule' => [[]];
    }

    /**
     * @param list<array{list<string>, TimeRuleMode, list<array{startTime: string, endTime: string}>}> $rules
     */
    #[DataProvider('ruleSetsOfTheDaySchedulesProvider')]
    public function testOpeningPeriodsAgreeWithThePublicPage(array $rules): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules($rules);
        $publicPageTimeRangeContainer = $this->buildMapConfigBuilder([self::MAP_NAME => new MapDefinitionConverter()->toPivot($mapDefinition, [])['time_ranges']])
            ->buildMapConfig(self::MAP_NAME)
            ->timeRangeContainer;
        $isOpenOnPublicPage = static fn (DateTimeImmutable $instant): bool => $publicPageTimeRangeContainer->matches(DatePoint::createFromInterface($instant));

        $daySchedules = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2025-12-22 10:00'), 7);

        $this->assertCount(7, $daySchedules);
        foreach ($daySchedules as $dayIndex => $daySchedule) {
            $startOfNextDay = $daySchedules[$dayIndex + 1]->startOfDay ?? $this->at('2025-12-29 00:00');

            foreach ($daySchedule->openingPeriods as $openingPeriod) {
                $this->assertTrue($isOpenOnPublicPage($openingPeriod->opensAt));
                $this->assertTrue($isOpenOnPublicPage($openingPeriod->closesAt->modify('-1 minute')));
                if ($openingPeriod->opensAt != $daySchedule->startOfDay) {
                    $this->assertFalse($isOpenOnPublicPage($openingPeriod->opensAt->modify('-1 minute')));
                }
                if ($openingPeriod->closesAt != $startOfNextDay) {
                    $this->assertFalse($isOpenOnPublicPage($openingPeriod->closesAt));
                }
            }
        }
    }

    public function testMapWithoutRuleIsOpenAllDayEveryDayWithoutDecidingRule(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([]);

        $daySchedules = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2025-12-22 10:00'), 7);

        $this->assertCount(7, $daySchedules);
        foreach ($daySchedules as $daySchedule) {
            $this->assertCount(1, $daySchedule->openingPeriods);
            $this->assertSame($daySchedule->startOfDay->format(DateTimeInterface::ATOM), $daySchedule->openingPeriods[0]->opensAt->format(DateTimeInterface::ATOM));
            $this->assertSame('00:00', $daySchedule->openingPeriods[0]->closesAt->format('H:i'));
            $this->assertNull($daySchedule->decidingRulePosition);
            $this->assertFalse($daySchedule->isParticularDay());
        }
        $this->assertSame('2025-12-23', $daySchedules[0]->openingPeriods[0]->closesAt->format('Y-m-d'));
    }

    public function testHolidayRuleUnderTheWeekdayRuleDoesNotChangeTheHoliday(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([
            [['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], TimeRuleMode::TimeSlots, [['startTime' => '08:00', 'endTime' => '18:00']]],
            [['french_holidays'], TimeRuleMode::ClosedAllDay, []],
        ]);

        $daySchedules = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2025-12-22 10:00'), 7);

        $christmas = $daySchedules[3];
        $this->assertSame('2025-12-25', $christmas->startOfDay->format('Y-m-d'));
        $this->assertCount(1, $christmas->openingPeriods);
        $this->assertSame('08:00', $christmas->openingPeriods[0]->opensAt->format('H:i'));
        $this->assertSame('18:01', $christmas->openingPeriods[0]->closesAt->format('H:i'));
        $this->assertSame(0, $christmas->decidingRulePosition);
        $this->assertSame('Noël', $christmas->particularDayName);
        $this->assertFalse($daySchedules[0]->isParticularDay());

        $particularDaySchedules = $this->calculator->calculateParticularDaySchedules($mapDefinition, $this->at('2025-12-22 10:00'), 10);

        $this->assertSame('2025-12-25', $particularDaySchedules[0]->startOfDay->format('Y-m-d'));
        $this->assertSame('2026-01-01', $particularDaySchedules[1]->startOfDay->format('Y-m-d'));
        foreach ([$particularDaySchedules[0], $particularDaySchedules[1]] as $particularDaySchedule) {
            $this->assertCount(1, $particularDaySchedule->openingPeriods);
            $this->assertSame(0, $particularDaySchedule->decidingRulePosition);
        }
    }

    public function testHolidayRuleOverTheWeekdayRuleClosesTheHoliday(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([
            [['french_holidays'], TimeRuleMode::ClosedAllDay, []],
            [['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], TimeRuleMode::TimeSlots, [['startTime' => '08:00', 'endTime' => '18:00']]],
        ]);

        $christmas = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2025-12-22 10:00'), 7)[3];

        $this->assertSame([], $christmas->openingPeriods);
        $this->assertSame(0, $christmas->decidingRulePosition);
    }

    public function testHolidayNamesAnAnnualDateFallingOnTheSameDay(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([
            [['12-25'], TimeRuleMode::ClosedAllDay, []],
            [['christmas'], TimeRuleMode::ClosedAllDay, []],
        ]);

        $particularDaySchedules = $this->calculator->calculateParticularDaySchedules($mapDefinition, $this->at('2025-12-22 10:00'), 1);

        $this->assertCount(1, $particularDaySchedules);
        $this->assertSame('2025-12-25', $particularDaySchedules[0]->startOfDay->format('Y-m-d'));
        $this->assertSame('Noël', $particularDaySchedules[0]->particularDayName);
    }

    public function testParticularDaysCoverTheYearStartingTodayAndStopAtTheMaximumCount(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([
            [['12-22', '12-21', '12-23'], TimeRuleMode::ClosedAllDay, []],
        ]);
        $now = $this->at('2025-12-22 10:00');

        $particularDaySchedules = $this->calculator->calculateParticularDaySchedules($mapDefinition, $now, 10);
        $particularDays = array_map(
            static fn (DaySchedule $daySchedule): string => $daySchedule->startOfDay->format('Y-m-d'),
            $particularDaySchedules,
        );

        $this->assertSame(['2025-12-22', '2025-12-23', '2026-12-21'], $particularDays);
        $this->assertSame('22/12', $particularDaySchedules[0]->particularDayName);
        $this->assertCount(1, $this->calculator->calculateParticularDaySchedules($mapDefinition, $now, 1));
    }

    public function testParticularDayWindowEndsTheDayBeforeTheSameDateOneYearLater(): void
    {
        $now = $this->at('2025-12-22 10:00');

        $lastDayOfTheWindow = $this->buildMapDefinitionWithRules([[['2026-12-21'], TimeRuleMode::ClosedAllDay, []]]);
        $dayAfterTheWindow = $this->buildMapDefinitionWithRules([[['2026-12-22'], TimeRuleMode::ClosedAllDay, []]]);

        $this->assertCount(1, $this->calculator->calculateParticularDaySchedules($lastDayOfTheWindow, $now, 10));
        $this->assertSame([], $this->calculator->calculateParticularDaySchedules($dayAfterTheWindow, $now, 10));
    }

    public function testDayScheduleOfAClockChangeDayKeepsTheWallClockTimes(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([
            [['2026-03-29'], TimeRuleMode::TimeSlots, [['startTime' => '02:00', 'endTime' => '03:30']]],
            [['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], TimeRuleMode::TimeSlots, [['startTime' => '08:00', 'endTime' => '18:00']]],
        ]);

        $clockChangeDay = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2026-03-26 10:00'), 7)[3];

        $this->assertSame('2026-03-29', $clockChangeDay->startOfDay->format('Y-m-d'));
        $this->assertCount(1, $clockChangeDay->openingPeriods);
        $this->assertSame('2026-03-29T03:00:00+02:00', $clockChangeDay->openingPeriods[0]->opensAt->format(DateTimeInterface::ATOM));
        $this->assertSame('2026-03-29T03:31:00+02:00', $clockChangeDay->openingPeriods[0]->closesAt->format(DateTimeInterface::ATOM));

        $mapDefinitionWithDailySlot = $this->buildMapDefinitionWithRules([
            [['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], TimeRuleMode::TimeSlots, [['startTime' => '08:00', 'endTime' => '18:00']]],
        ]);

        $springClockChangeDay = $this->calculator->calculateDaySchedules($mapDefinitionWithDailySlot, $this->at('2026-03-26 10:00'), 7)[3];

        $this->assertSame('2026-03-29T08:00:00+02:00', $springClockChangeDay->openingPeriods[0]->opensAt->format(DateTimeInterface::ATOM));
        $this->assertSame('2026-03-29T18:01:00+02:00', $springClockChangeDay->openingPeriods[0]->closesAt->format(DateTimeInterface::ATOM));

        $autumnClockChangeDay = $this->calculator->calculateDaySchedules($mapDefinitionWithDailySlot, $this->at('2026-10-22 10:00'), 7)[3];

        $this->assertSame('2026-10-25', $autumnClockChangeDay->startOfDay->format('Y-m-d'));
        $this->assertCount(1, $autumnClockChangeDay->openingPeriods);
        $this->assertSame('2026-10-25T08:00:00+01:00', $autumnClockChangeDay->openingPeriods[0]->opensAt->format(DateTimeInterface::ATOM));
        $this->assertSame('2026-10-25T18:01:00+01:00', $autumnClockChangeDay->openingPeriods[0]->closesAt->format(DateTimeInterface::ATOM));
    }

    public function testSlotInsideTheRepeatedAutumnHourGivesTwoPeriods(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([
            [['Sunday'], TimeRuleMode::TimeSlots, [['startTime' => '02:00', 'endTime' => '02:30']]],
        ]);

        $autumnClockChangeDay = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2026-10-22 10:00'), 7)[3];

        $this->assertCount(2, $autumnClockChangeDay->openingPeriods);
        $this->assertSame('2026-10-25T02:00:00+02:00', $autumnClockChangeDay->openingPeriods[0]->opensAt->format(DateTimeInterface::ATOM));
        $this->assertSame('2026-10-25T02:31:00+02:00', $autumnClockChangeDay->openingPeriods[0]->closesAt->format(DateTimeInterface::ATOM));
        $this->assertSame('2026-10-25T02:00:00+01:00', $autumnClockChangeDay->openingPeriods[1]->opensAt->format(DateTimeInterface::ATOM));
        $this->assertSame('2026-10-25T02:31:00+01:00', $autumnClockChangeDay->openingPeriods[1]->closesAt->format(DateTimeInterface::ATOM));
    }

    /**
     * @return iterable<string, array{DateTimeImmutable, list<array{list<string>, TimeRuleMode, list<array{startTime: string, endTime: string}>}>}>
     */
    public static function clockChangeDayAfterTheChangeProvider(): iterable
    {
        $everyDay = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $instants = [
            'spring change day at 03:30' => '2026-03-29T03:30:00+02:00',
            'spring change day at 23:59' => '2026-03-29T23:59:00+02:00',
            'autumn change day in the repeated hour' => '2026-10-25T02:30:00+01:00',
            'autumn change day at 10:00' => '2026-10-25T10:00:00+01:00',
        ];
        $ruleSets = [
            'no rule' => [],
            'open all day' => [[$everyDay, TimeRuleMode::OpenAllDay, []]],
            'closed all day' => [[$everyDay, TimeRuleMode::ClosedAllDay, []]],
        ];

        foreach ($instants as $instantLabel => $instant) {
            foreach ($ruleSets as $ruleSetLabel => $rules) {
                yield $instantLabel . ', ' . $ruleSetLabel => [new DateTimeImmutable($instant)->setTimezone(new DateTimeZone('Europe/Paris')), $rules];
            }
        }
    }

    /**
     * @param list<array{list<string>, TimeRuleMode, list<array{startTime: string, endTime: string}>}> $rules
     */
    #[DataProvider('clockChangeDayAfterTheChangeProvider')]
    public function testTodayStartsAtMidnightOnAClockChangeDayOnceTheClocksHaveChanged(DateTimeImmutable $now, array $rules): void
    {
        $daySchedules = $this->calculator->calculateDaySchedules($this->buildMapDefinitionWithRules($rules), $now, 7);

        $this->assertCount(7, $daySchedules);
        $this->assertSame($now->format('Y-m-d') . ' 00:00', $daySchedules[0]->startOfDay->format('Y-m-d H:i'));
    }

    public function testMorningSlotOfAClockChangeDayIsKeptOnceTheClocksHaveChanged(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([
            [['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], TimeRuleMode::TimeSlots, [['startTime' => '00:00', 'endTime' => '12:00']]],
        ]);

        $springToday = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2026-03-29 10:00'), 7)[0];

        $this->assertSame('2026-03-29T00:00:00+01:00', $springToday->startOfDay->format(DateTimeInterface::ATOM));
        $this->assertCount(1, $springToday->openingPeriods);
        $this->assertSame('2026-03-29T00:00:00+01:00', $springToday->openingPeriods[0]->opensAt->format(DateTimeInterface::ATOM));
        $this->assertSame('2026-03-29T12:01:00+02:00', $springToday->openingPeriods[0]->closesAt->format(DateTimeInterface::ATOM));

        $autumnToday = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2026-10-25 10:00'), 7)[0];

        $this->assertSame('2026-10-25T00:00:00+02:00', $autumnToday->startOfDay->format(DateTimeInterface::ATOM));
        $this->assertCount(1, $autumnToday->openingPeriods);
        $this->assertSame('2026-10-25T00:00:00+02:00', $autumnToday->openingPeriods[0]->opensAt->format(DateTimeInterface::ATOM));
        $this->assertSame('2026-10-25T12:01:00+01:00', $autumnToday->openingPeriods[0]->closesAt->format(DateTimeInterface::ATOM));
    }

    /**
     * @return iterable<string, array{string, list<array{startTime: string, endTime: string}>, list<array{int, int}>}>
     */
    public static function wallClockIntervalsOfAClockChangeDayProvider(): iterable
    {
        $springDay = '2026-03-29';
        $autumnDay = '2026-10-25';

        yield 'spring, slot starting inside the skipped hour' => [$springDay, [['startTime' => '02:30', 'endTime' => '10:00']], [[180, 601]]];
        yield 'spring, slot ending after the skipped hour starts' => [$springDay, [['startTime' => '02:00', 'endTime' => '03:30']], [[180, 211]]];
        yield 'spring, slot ending inside the skipped hour' => [$springDay, [['startTime' => '00:30', 'endTime' => '02:15']], [[30, 120]]];
        yield 'spring, slot wholly inside the skipped hour' => [$springDay, [['startTime' => '02:10', 'endTime' => '02:40']], []];
        yield 'spring, slot across the skipped hour' => [$springDay, [['startTime' => '01:00', 'endTime' => '18:00']], [[60, 1081]]];
        yield 'spring, two slots around a closed part of the skipped hour' => [
            $springDay,
            [['startTime' => '01:00', 'endTime' => '02:10'], ['startTime' => '02:40', 'endTime' => '18:00']],
            [[60, 1081]],
        ];
        yield 'autumn, slot inside the repeated hour' => [$autumnDay, [['startTime' => '02:00', 'endTime' => '02:30']], [[120, 151]]];
        yield 'autumn, two slots inside the repeated hour' => [
            $autumnDay,
            [['startTime' => '02:00', 'endTime' => '02:09'], ['startTime' => '02:30', 'endTime' => '02:59']],
            [[120, 130], [150, 180]],
        ];
        yield 'autumn, slot starting inside the repeated hour' => [$autumnDay, [['startTime' => '02:30', 'endTime' => '06:00']], [[150, 361]]];
    }

    /**
     * @param list<array{startTime: string, endTime: string}> $timeSlots
     * @param list<array{int, int}>                           $expectedBounds
     */
    #[DataProvider('wallClockIntervalsOfAClockChangeDayProvider')]
    public function testWallClockIntervalsOfAClockChangeDay(string $clockChangeDate, array $timeSlots, array $expectedBounds): void
    {
        $everyDay = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $mapDefinition = $this->buildMapDefinitionWithRules([[$everyDay, TimeRuleMode::TimeSlots, $timeSlots]]);
        $firstShownDay = $this->at($clockChangeDate . ' 10:00')->modify('-3 days');

        $clockChangeDaySchedule = $this->calculator->calculateDaySchedules($mapDefinition, $firstShownDay, 7)[3];

        $this->assertSame($clockChangeDate, $clockChangeDaySchedule->startOfDay->format('Y-m-d'));
        $this->assertSame($expectedBounds, $this->listBoundsOfWallClockIntervals($clockChangeDaySchedule));
    }

    public function testWallClockIntervalsOfAClockChangeDayWithoutRuleOrWithOpenAllDay(): void
    {
        $firstShownDay = $this->at('2026-03-26 10:00');
        $openAllDayRule = [['Sunday'], TimeRuleMode::OpenAllDay, []];

        $withoutRule = $this->calculator->calculateDaySchedules($this->buildMapDefinitionWithRules([]), $firstShownDay, 7)[3];
        $openAllDay = $this->calculator->calculateDaySchedules($this->buildMapDefinitionWithRules([$openAllDayRule]), $firstShownDay, 7)[3];

        $this->assertSame([[0, 1440]], $this->listBoundsOfWallClockIntervals($withoutRule));
        $this->assertSame([[0, 1440]], $this->listBoundsOfWallClockIntervals($openAllDay));
    }

    /**
     * America/Nuuk jumps from Saturday 28/03/2026 23:00 to Sunday 00:00, America/Havana from Sunday 08/03/2026 00:00
     * to 01:00.
     *
     * @return iterable<string, array{string, string, list<array{list<string>, TimeRuleMode, list<array{startTime: string, endTime: string}>}>, list<array{int, int}>}>
     */
    public static function wallClockIntervalsOfAJumpNextToMidnightProvider(): iterable
    {
        $everyDay = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

        yield 'jump ending at midnight, slot wholly inside the skipped hour' => [
            'America/Nuuk',
            '2026-03-28',
            [[$everyDay, TimeRuleMode::TimeSlots, [['startTime' => '23:00', 'endTime' => '23:59']]]],
            [],
        ];
        yield 'jump ending at midnight, slot open when the clocks jump' => [
            'America/Nuuk',
            '2026-03-28',
            [[$everyDay, TimeRuleMode::TimeSlots, [['startTime' => '10:00', 'endTime' => '23:30']]]],
            [[600, 1440]],
        ];
        yield 'jump starting at midnight, no rule' => ['America/Havana', '2026-03-08', [], [[60, 1440]]];
    }

    /**
     * @param list<array{list<string>, TimeRuleMode, list<array{startTime: string, endTime: string}>}> $rules
     * @param list<array{int, int}>                                                                    $expectedBounds
     */
    #[DataProvider('wallClockIntervalsOfAJumpNextToMidnightProvider')]
    public function testWallClockIntervalsOfAJumpNextToMidnight(string $timeZoneName, string $clockChangeDate, array $rules, array $expectedBounds): void
    {
        $firstShownDay = new DateTimeImmutable($clockChangeDate . ' 10:00', new DateTimeZone($timeZoneName))->modify('-3 days');

        $clockChangeDaySchedule = $this->calculator->calculateDaySchedules($this->buildMapDefinitionWithRules($rules), $firstShownDay, 7)[3];

        $this->assertSame($clockChangeDate, $clockChangeDaySchedule->startOfDay->format('Y-m-d'));
        $this->assertSame($expectedBounds, $this->listBoundsOfWallClockIntervals($clockChangeDaySchedule));
    }

    public function testWallClockIntervalsOfADayNoRuleAppliesToAreEmpty(): void
    {
        $mapDefinition = $this->buildMapDefinitionWithRules([[['Monday'], TimeRuleMode::OpenAllDay, []]]);

        $daySchedules = $this->calculator->calculateDaySchedules($mapDefinition, $this->at('2025-12-22 10:00'), 7);

        $this->assertSame([[0, 1440]], $this->listBoundsOfWallClockIntervals($daySchedules[0]));
        $this->assertSame([], $daySchedules[1]->wallClockIntervals);
    }

    public function testActiveManualClosureDoesNotChangeTheDaySchedules(): void
    {
        $mapDefinition = $this->buildWeekdaysMapDefinition();
        $now = $this->at('2025-12-22 10:00');
        $schedulesWithoutClosure = $this->calculator->calculateDaySchedules($mapDefinition, $now, 7);

        $mapDefinition->closeManually($this->at('2025-12-22 09:00'), $this->at('2025-12-24 09:00'));

        $this->assertEquals($schedulesWithoutClosure, $this->calculator->calculateDaySchedules($mapDefinition, $now, 7));
    }

    /**
     * @param list<array{list<string>, TimeRuleMode, list<array{startTime: string, endTime: string}>}> $rules
     */
    private function buildMapDefinitionWithRules(array $rules): MapDefinition
    {
        $mapDefinition = new MapDefinition(self::MAP_NAME, 48.8575, 2.3514, 12, 5000, 600, null, $this->at('2025-01-01 00:00'));
        foreach ($rules as [$days, $mode, $timeSlots]) {
            $mapDefinition->appendTimeRule($days, $mode, $timeSlots);
        }

        return $mapDefinition;
    }

    /**
     * @param list<array<string, mixed>> $pivotTimeRanges
     */
    private function buildTimeRangeContainer(array $pivotTimeRanges): TimeRangeContainer
    {
        return $this->buildMapConfigBuilder([self::MAP_NAME => $pivotTimeRanges])->buildMapConfig(self::MAP_NAME)->timeRangeContainer;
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
            new PivotMapConfigurationValidator(Validation::createValidator()),
            new Clock(),
        );
    }

    /**
     * @return list<array{int, int}>
     */
    private function listBoundsOfWallClockIntervals(DaySchedule $daySchedule): array
    {
        return array_map(
            static fn (WallClockInterval $wallClockInterval): array => [$wallClockInterval->startMinute, $wallClockInterval->endMinute],
            $daySchedule->wallClockIntervals,
        );
    }

    private function at(string $dateTime): DateTimeImmutable
    {
        return new DateTimeImmutable($dateTime, new DateTimeZone('Europe/Paris'));
    }
}
