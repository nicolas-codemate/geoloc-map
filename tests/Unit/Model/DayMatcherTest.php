<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Enum\DayMatcherType;
use App\Enum\FrenchHoliday;
use App\Exception\InvalidDayMatcherException;
use App\Model\DayMatcher;
use App\Service\FrenchHolidayCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;

class DayMatcherTest extends TestCase
{
    private FrenchHolidayCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new FrenchHolidayCalculator();
    }

    public function testMatchesDayOfWeek(): void
    {
        $matcher = DayMatcher::fromString('Monday');
        $monday = new DatePoint('2025-05-05'); // Monday
        $tuesday = new DatePoint('2025-05-06'); // Tuesday

        $this->assertTrue($matcher->matches($monday, $this->calculator));
        $this->assertFalse($matcher->matches($tuesday, $this->calculator));
    }

    public function testMatchesDayOfWeekCaseInsensitive(): void
    {
        $matcher = DayMatcher::fromString('monday');
        $monday = new DatePoint('2025-05-05');

        $this->assertTrue($matcher->matches($monday, $this->calculator));
    }

    public function testMatchesFixedMonthDay(): void
    {
        $matcher = DayMatcher::fromString('12-25');
        $christmas2025 = new DatePoint('2025-12-25');
        $christmas2026 = new DatePoint('2026-12-25');
        $notChristmas = new DatePoint('2025-12-24');

        $this->assertTrue($matcher->matches($christmas2025, $this->calculator));
        $this->assertTrue($matcher->matches($christmas2026, $this->calculator));
        $this->assertFalse($matcher->matches($notChristmas, $this->calculator));
    }

    public function testMatchesFullDate(): void
    {
        $matcher = DayMatcher::fromString('2025-12-24');
        $date2025 = new DatePoint('2025-12-24');
        $date2026 = new DatePoint('2026-12-24');

        $this->assertTrue($matcher->matches($date2025, $this->calculator));
        $this->assertFalse($matcher->matches($date2026, $this->calculator));
    }

    public function testMatchesHolidayKeyword(): void
    {
        $matcher = DayMatcher::fromString('labor_day');
        $laborDay2025 = new DatePoint('2025-05-01');
        $notLaborDay = new DatePoint('2025-05-02');

        $this->assertTrue($matcher->matches($laborDay2025, $this->calculator));
        $this->assertFalse($matcher->matches($notLaborDay, $this->calculator));
    }

    public function testMatchesEasterMonday(): void
    {
        $matcher = DayMatcher::fromString('easter_monday');
        $easterMonday2025 = new DatePoint('2025-04-21');
        $notEasterMonday = new DatePoint('2025-04-20');

        $this->assertTrue($matcher->matches($easterMonday2025, $this->calculator));
        $this->assertFalse($matcher->matches($notEasterMonday, $this->calculator));
    }

    public function testMatchesAllFrenchHolidays(): void
    {
        $matcher = DayMatcher::fromString('french_holidays');
        
        // Test some holidays
        $newYear = new DatePoint('2025-01-01');
        $easterMonday = new DatePoint('2025-04-21');
        $laborDay = new DatePoint('2025-05-01');
        $ascension = new DatePoint('2025-05-29');
        $bastilleDay = new DatePoint('2025-07-14');
        $christmas = new DatePoint('2025-12-25');
        $regularDay = new DatePoint('2025-06-15');

        $this->assertTrue($matcher->matches($newYear, $this->calculator));
        $this->assertTrue($matcher->matches($easterMonday, $this->calculator));
        $this->assertTrue($matcher->matches($laborDay, $this->calculator));
        $this->assertTrue($matcher->matches($ascension, $this->calculator));
        $this->assertTrue($matcher->matches($bastilleDay, $this->calculator));
        $this->assertTrue($matcher->matches($christmas, $this->calculator));
        $this->assertFalse($matcher->matches($regularDay, $this->calculator));
    }

    public function testInvalidDayFormatThrowsException(): void
    {
        $this->expectException(InvalidDayMatcherException::class);
        DayMatcher::fromString('invalid_format');
    }

    public function testToString(): void
    {
        $mondayMatcher = DayMatcher::fromString('Monday');
        $this->assertEquals('Monday', (string) $mondayMatcher);

        $dateMatcher = DayMatcher::fromString('2025-12-25');
        $this->assertEquals('2025-12-25', (string) $dateMatcher);

        $holidayMatcher = DayMatcher::fromString('labor_day');
        $this->assertEquals('labor_day', (string) $holidayMatcher);

        $allHolidaysMatcher = DayMatcher::fromString('french_holidays');
        $this->assertEquals('french_holidays', (string) $allHolidaysMatcher);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function existingDateProvider(): iterable
    {
        yield 'weekday' => ['Monday', true];
        yield 'holiday keyword' => ['labor_day', true];
        yield 'all holidays' => ['french_holidays', true];
        yield 'annual leap day' => ['02-29', true];
        yield 'annual regular date' => ['12-24', true];
        yield 'annual 30 February' => ['02-30', false];
        yield 'annual month 13' => ['13-01', false];
        yield 'full leap day' => ['2024-02-29', true];
        yield 'full 29 February of a regular year' => ['2025-02-29', false];
        yield 'full 30 February' => ['2025-02-30', false];
    }

    #[DataProvider('existingDateProvider')]
    public function testDesignatesAnExistingDate(string $day, bool $expectedExisting): void
    {
        $this->assertSame($expectedExisting, DayMatcher::fromString($day)->designatesAnExistingDate());
    }

    public function testGetTypeTellsTheKindOfDay(): void
    {
        $this->assertSame(DayMatcherType::DayOfWeek, DayMatcher::fromString('monday')->getType());
        $this->assertSame(DayMatcherType::FixedMonthDay, DayMatcher::fromString('05-01')->getType());
        $this->assertSame(DayMatcherType::FullDate, DayMatcher::fromString('2025-12-24')->getType());
        $this->assertSame(DayMatcherType::Holiday, DayMatcher::fromString('LABOR_DAY')->getType());
        $this->assertSame(DayMatcherType::AllFrenchHolidays, DayMatcher::fromString('french_holidays')->getType());
    }
}
