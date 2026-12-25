<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\FrenchHolidayCalculator;
use App\Service\ShadowedTimeRuleDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ShadowedTimeRuleDetectorTest extends TestCase
{
    private const array WORKING_WEEK = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    private const array EVERY_WEEKDAY = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private const array EVERY_HOLIDAY_KEYWORD = [
        'new_year',
        'easter_monday',
        'labor_day',
        'victory_day',
        'ascension',
        'whit_monday',
        'bastille_day',
        'assumption',
        'all_saints',
        'armistice',
        'christmas',
    ];

    /**
     * @return iterable<string, array{list<list<string>>, list<int>}>
     */
    public static function rulesProvider(): iterable
    {
        yield 'no rule' => [[], []];
        yield 'holidays then weekdays: weekdays still apply' => [[['french_holidays'], self::WORKING_WEEK], []];
        yield 'weekdays then a weekday of the week' => [[self::WORKING_WEEK, ['Monday']], [1]];
        yield 'same weekday twice' => [[['Monday'], ['monday']], [1]];
        yield 'weekday not covered' => [[['Monday'], ['Tuesday']], []];
        yield 'one covered and one not covered weekday' => [[['Monday'], ['Monday', 'Tuesday']], []];
        yield 'every weekday covers everything' => [[self::EVERY_WEEKDAY, ['christmas'], ['12-25'], ['2025-12-24'], ['french_holidays']], [1, 2, 3, 4]];
        yield 'all holidays then one keyword' => [[['french_holidays'], ['christmas']], [1]];
        yield 'one keyword then all holidays' => [[['christmas'], ['french_holidays']], []];
        yield 'annual date then the keyword of that date' => [[['12-25'], ['christmas']], [1]];
        yield 'keyword then the annual date of that holiday' => [[['christmas'], ['12-25']], [1]];
        yield 'mobile holiday has no annual date' => [[['05-01'], ['easter_monday']], []];
        yield 'all holidays then an annual holiday date' => [[['french_holidays'], ['12-25']], [1]];
        yield 'all holidays then an annual date that is not a holiday' => [[['french_holidays'], ['12-24']], []];
        yield 'weekdays then a full date on a weekday' => [[self::WORKING_WEEK, ['2025-12-24']], [1]];
        yield 'weekdays then a full date on a weekend' => [[self::WORKING_WEEK, ['2025-12-27']], []];
        yield 'all holidays then the full date of Easter Monday' => [[['french_holidays'], ['2025-04-21']], [1]];
        yield 'annual date then a full date with that month and day' => [[['12-24'], ['2025-12-24']], [1]];
        yield 'same full date twice' => [[['2025-12-24'], ['2025-12-24']], [1]];
        yield 'keyword then the full date of that holiday' => [[['easter_monday'], ['2025-04-21']], [1]];
        yield 'coverage is the union of the earlier rules' => [[['Monday'], ['Tuesday'], ['Monday', 'Tuesday']], [2]];
        yield 'later rules do not cover earlier ones' => [[['Monday', 'Tuesday'], ['Monday']], [1]];
        yield 'unparseable days are ignored' => [[['Monday'], ['someday', 'Monday']], [1]];
        yield 'a rule with only unparseable days is never reported' => [[['Monday'], ['someday']], []];
        yield 'a rule without days is never reported' => [[['Monday'], []], []];
        yield 'a date that does not exist is not covered by its weekday' => [[['Monday'], ['2025-02-30']], []];
        yield 'Monday then Easter Monday' => [[['Monday'], ['easter_monday']], [1]];
        yield 'Monday then Whit Monday' => [[['Monday'], ['whit_monday']], [1]];
        yield 'Thursday then Ascension' => [[['Thursday'], ['ascension']], [1]];
        yield 'Tuesday then Easter Monday' => [[['Tuesday'], ['easter_monday']], []];
        yield 'Monday then Ascension' => [[['Monday'], ['ascension']], []];
        yield 'Monday then a fixed date holiday' => [[['Monday'], ['christmas']], []];
        yield 'the eleven holiday keywords in one rule then all holidays' => [[self::EVERY_HOLIDAY_KEYWORD, ['french_holidays']], [1]];
        yield 'the eleven holiday keywords in eleven rules then all holidays' => [[...array_map(static fn (string $keyword): array => [$keyword], self::EVERY_HOLIDAY_KEYWORD), ['french_holidays']], [11]];
        yield 'ten holiday keywords then all holidays' => [[array_values(array_diff(self::EVERY_HOLIDAY_KEYWORD, ['christmas'])), ['french_holidays']], []];
        yield 'the eight fixed dates and Monday then all holidays' => [[['01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25', 'Monday'], ['french_holidays']], []];
        yield 'the eight fixed dates, Monday and Thursday then all holidays' => [[['01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25', 'Monday', 'Thursday'], ['french_holidays']], [1]];
    }

    /**
     * @param list<list<string>> $pivotDaysOfEachRule
     * @param list<int> $expectedShadowedRuleIndexes
     */
    #[DataProvider('rulesProvider')]
    public function testFindShadowedRuleIndexes(array $pivotDaysOfEachRule, array $expectedShadowedRuleIndexes): void
    {
        $detector = new ShadowedTimeRuleDetector(new FrenchHolidayCalculator());

        $this->assertSame($expectedShadowedRuleIndexes, $detector->findShadowedRuleIndexes($pivotDaysOfEachRule));
    }
}
