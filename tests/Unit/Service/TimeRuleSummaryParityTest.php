<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\DayMatcherType;
use App\Enum\FrenchDateFormat;
use App\Enum\FrenchHoliday;
use App\Enum\TimeRuleMode;
use App\Enum\Weekday;
use App\Exception\InvalidDayMatcherException;
use App\Form\DataTransformer\DayListTransformer;
use App\Form\DataTransformer\FrenchTimeTransformer;
use App\Model\DayMatcher;
use App\Service\TimeRuleSummaryFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The same fixture is read by tests/js/time_rule_summary.test.mjs: a summary, a time or a date check that changes on one side only breaks that side's test.
 *
 * @phpstan-type TimeSlots list<array{startTime: string, endTime: string}>
 * @phpstan-type Form array{checkedWeekdays: list<string>, includesAllFrenchHolidays: bool, holidayNames: list<string>, dates: list<string>, timeSlots: TimeSlots}
 * @phpstan-type SummaryCase array{name: string, pivotDays: list<string>, mode: string, timeSlots: TimeSlots, form: Form, summary: string}
 * @phpstan-type Fixture array{weekdayLabels: list<string>, timeRuleModes: array<string, string>, summaries: list<SummaryCase>, timeInputs: list<array{typed: string, normalized: string}>, typedDates: list<array{typed: string, exists: bool}>}
 */
class TimeRuleSummaryParityTest extends TestCase
{
    /**
     * @return Fixture
     */
    private static function readFixture(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../../Fixtures/time_rule_summaries.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return iterable<string, array{SummaryCase}>
     */
    public static function summaryCaseProvider(): iterable
    {
        foreach (self::readFixture()['summaries'] as $summaryCase) {
            yield $summaryCase['name'] => [$summaryCase];
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function timeInputProvider(): iterable
    {
        foreach (self::readFixture()['timeInputs'] as $timeInput) {
            yield sprintf('typed "%s"', $timeInput['typed']) => [$timeInput['typed'], $timeInput['normalized']];
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function typedDateProvider(): iterable
    {
        foreach (self::readFixture()['typedDates'] as $typedDate) {
            yield sprintf('typed "%s"', $typedDate['typed']) => [$typedDate['typed'], $typedDate['exists']];
        }
    }

    public function testWeekdayLabelsAreTheFrenchLabelsInWeekOrder(): void
    {
        $frenchLabels = array_map(static fn (Weekday $weekday): string => $weekday->getFrenchLabel(), Weekday::cases());

        $this->assertSame($frenchLabels, self::readFixture()['weekdayLabels']);
    }

    public function testTimeRuleModesAreTheValuesOfTheModeCases(): void
    {
        $modeValuesByCaseName = [];
        foreach (TimeRuleMode::cases() as $mode) {
            $modeValuesByCaseName[lcfirst($mode->name)] = $mode->value;
        }

        $this->assertSame($modeValuesByCaseName, self::readFixture()['timeRuleModes']);
    }

    /**
     * @param SummaryCase $summaryCase
     */
    #[DataProvider('summaryCaseProvider')]
    public function testSummarizeGivesTheFixtureSummary(array $summaryCase): void
    {
        $summary = (new TimeRuleSummaryFormatter())->summarize($summaryCase['pivotDays'], TimeRuleMode::from($summaryCase['mode']), $summaryCase['timeSlots']);

        $this->assertSame($summaryCase['summary'], $summary);
    }

    /**
     * @param SummaryCase $summaryCase
     */
    #[DataProvider('summaryCaseProvider')]
    public function testFormFieldsDescribeThePivotDays(array $summaryCase): void
    {
        $form = $summaryCase['form'];

        $this->assertEquals($this->describePivotDaysAsFormFields($summaryCase['pivotDays']), [
            'checkedWeekdays' => $form['checkedWeekdays'],
            'includesAllFrenchHolidays' => $form['includesAllFrenchHolidays'],
            'holidayNames' => $form['holidayNames'],
            'dates' => $this->normalizeTypedDates($form['dates']),
        ]);
    }

    /**
     * @param SummaryCase $summaryCase
     */
    #[DataProvider('summaryCaseProvider')]
    public function testTypedTimeSlotsAreNormalizedToThePivotTimeSlots(array $summaryCase): void
    {
        $timeTransformer = new FrenchTimeTransformer();

        $normalizedTimeSlots = array_map(
            static fn (array $timeSlot): array => [
                'startTime' => $timeTransformer->reverseTransform($timeSlot['startTime']),
                'endTime' => $timeTransformer->reverseTransform($timeSlot['endTime']),
            ],
            $summaryCase['form']['timeSlots'],
        );

        $this->assertSame($summaryCase['timeSlots'], $normalizedTimeSlots);
    }

    #[DataProvider('timeInputProvider')]
    public function testTypedTimeIsNormalized(string $typed, string $expectedNormalizedTime): void
    {
        $this->assertSame($expectedNormalizedTime, (new FrenchTimeTransformer())->reverseTransform($typed));
    }

    #[DataProvider('typedDateProvider')]
    public function testTypedDateExistsOnlyWhenTheBrowserAcceptsIt(string $typedDate, bool $expectedExistence): void
    {
        $pivotDate = FrenchDateFormat::DayMonthAndYear->parseFrenchDate($typedDate)
            ?? FrenchDateFormat::DayAndMonth->parseFrenchDate($typedDate);
        $this->assertNotNull($pivotDate);

        $this->assertSame($expectedExistence, DayMatcher::fromString($pivotDate)->designatesAnExistingDate());
    }

    /**
     * @param list<string> $pivotDays
     *
     * @return array{checkedWeekdays: list<string>, includesAllFrenchHolidays: bool, holidayNames: list<string>, dates: list<string>}
     */
    private function describePivotDaysAsFormFields(array $pivotDays): array
    {
        $weekdays = [];
        $includesAllFrenchHolidays = false;
        $holidays = [];
        $annualDates = [];
        $fullDates = [];
        $unrecognizedDays = [];

        foreach ($pivotDays as $pivotDay) {
            try {
                $dayMatcher = DayMatcher::fromString($pivotDay);
            } catch (InvalidDayMatcherException) {
                $unrecognizedDays[] = $pivotDay;

                continue;
            }

            $normalizedDay = (string) $dayMatcher;
            match ($dayMatcher->getType()) {
                DayMatcherType::DayOfWeek => $weekdays[] = Weekday::from($normalizedDay),
                DayMatcherType::AllFrenchHolidays => $includesAllFrenchHolidays = true,
                DayMatcherType::Holiday => $holidays[] = FrenchHoliday::from($normalizedDay),
                DayMatcherType::FixedMonthDay => $annualDates[] = FrenchDateFormat::DayAndMonth->formatPivotDate($normalizedDay),
                DayMatcherType::FullDate => $fullDates[] = FrenchDateFormat::DayMonthAndYear->formatPivotDate($normalizedDay),
            };
        }

        $includesEveryHolidayKeyword = FrenchHoliday::areAllIncluded($holidays);

        $checkedWeekdays = array_values(array_filter(
            Weekday::cases(),
            static fn (Weekday $weekday): bool => in_array($weekday, $weekdays, true),
        ));

        return [
            'checkedWeekdays' => array_map(static fn (Weekday $weekday): string => $weekday->getFrenchLabel(), $checkedWeekdays),
            'includesAllFrenchHolidays' => $includesAllFrenchHolidays || $includesEveryHolidayKeyword,
            'holidayNames' => $includesEveryHolidayKeyword
                ? []
                : array_map(static fn (FrenchHoliday $holiday): string => $holiday->getFrenchLabel(), FrenchHoliday::inCalendarOrder($holidays)),
            'dates' => [...$annualDates, ...$fullDates, ...$unrecognizedDays],
        ];
    }

    /**
     * The readable dates go through the dates field of the server, which sorts them; the others stay last, as typed.
     *
     * @param list<string> $typedDates
     *
     * @return list<string>
     */
    private function normalizeTypedDates(array $typedDates): array
    {
        $readableTypedDates = [];
        $unreadableTypedDates = [];
        foreach ($typedDates as $typedDate) {
            $isReadable = null !== FrenchDateFormat::DayAndMonth->parseFrenchDate($typedDate)
                || null !== FrenchDateFormat::DayMonthAndYear->parseFrenchDate($typedDate);
            if ($isReadable) {
                $readableTypedDates[] = $typedDate;
            } else {
                $unreadableTypedDates[] = $typedDate;
            }
        }

        $dayListTransformer = new DayListTransformer();
        $savedDatesAsShownInTheField = $dayListTransformer->transform($dayListTransformer->reverseTransform(implode(', ', $readableTypedDates)));
        $savedDates = '' === $savedDatesAsShownInTheField ? [] : explode(', ', $savedDatesAsShownInTheField);

        return [...$savedDates, ...$unreadableTypedDates];
    }
}
