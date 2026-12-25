<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\FrenchHoliday;
use App\Enum\Weekday;
use App\Service\FrenchHolidayCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FrenchHolidayTest extends TestCase
{
    public function testAllHolidaysHaveUniqueKeywords(): void
    {
        $keywords = array_map(fn($h) => $h->getKeyword(), FrenchHoliday::cases());
        $this->assertCount(11, $keywords);
        $this->assertCount(11, array_unique($keywords), 'All holiday keywords must be unique');
    }

    /**
     * @return iterable<string, array{FrenchHoliday, string}>
     */
    public static function fixedMonthDayProvider(): iterable
    {
        yield 'new year' => [FrenchHoliday::NewYear, '01-01'];
        yield 'labor day' => [FrenchHoliday::LaborDay, '05-01'];
        yield 'victory day' => [FrenchHoliday::VictoryDay, '05-08'];
        yield 'bastille day' => [FrenchHoliday::BastilleDay, '07-14'];
        yield 'assumption' => [FrenchHoliday::Assumption, '08-15'];
        yield 'all saints' => [FrenchHoliday::AllSaints, '11-01'];
        yield 'armistice' => [FrenchHoliday::Armistice, '11-11'];
        yield 'christmas' => [FrenchHoliday::Christmas, '12-25'];
    }

    #[DataProvider('fixedMonthDayProvider')]
    public function testAFixedHolidayHasAMonthDayAndNoFixedWeekday(FrenchHoliday $holiday, string $expectedMonthDay): void
    {
        $this->assertSame($expectedMonthDay, $holiday->getFixedMonthDay());
        $this->assertNull($holiday->getFixedWeekday());
    }

    public function testAMovingHolidayHasNoFixedMonthDay(): void
    {
        $this->assertNull(FrenchHoliday::EasterMonday->getFixedMonthDay());
        $this->assertNull(FrenchHoliday::Ascension->getFixedMonthDay());
        $this->assertNull(FrenchHoliday::WhitMonday->getFixedMonthDay());
    }

    public function testGetFixedWeekdayMatchesTheCalculatedDateOfMobileHolidays(): void
    {
        $calculator = new FrenchHolidayCalculator();
        $expectedWeekdayByMobileHoliday = [
            [FrenchHoliday::EasterMonday, Weekday::Monday],
            [FrenchHoliday::WhitMonday, Weekday::Monday],
            [FrenchHoliday::Ascension, Weekday::Thursday],
        ];

        foreach ($expectedWeekdayByMobileHoliday as [$holiday, $expectedWeekday]) {
            $this->assertSame($expectedWeekday, $holiday->getFixedWeekday());

            foreach ([2024, 2025, 2026, 2027, 2030] as $year) {
                $this->assertSame(
                    $expectedWeekday->value,
                    $calculator->getHolidayDate($holiday, $year)->format('l'),
                    sprintf('%s in %d', $holiday->value, $year),
                );
            }
        }
    }

    public function testFromKeywordReturnsCorrectHoliday(): void
    {
        $this->assertSame(FrenchHoliday::NewYear, FrenchHoliday::fromKeyword('new_year'));
        $this->assertSame(FrenchHoliday::EasterMonday, FrenchHoliday::fromKeyword('easter_monday'));
        $this->assertSame(FrenchHoliday::BastilleDay, FrenchHoliday::fromKeyword('bastille_day'));
    }

    public function testFromKeywordIsCaseInsensitive(): void
    {
        $this->assertSame(FrenchHoliday::LaborDay, FrenchHoliday::fromKeyword('LABOR_DAY'));
        $this->assertSame(FrenchHoliday::LaborDay, FrenchHoliday::fromKeyword('Labor_Day'));
    }

    public function testFromKeywordReturnsNullForInvalid(): void
    {
        $this->assertNull(FrenchHoliday::fromKeyword('invalid'));
        $this->assertNull(FrenchHoliday::fromKeyword(''));
        $this->assertNull(FrenchHoliday::fromKeyword('saint_patrick'));
    }

    public function testEveryHolidayHasADistinctNonEmptyFrenchName(): void
    {
        $frenchNames = array_map(static fn (FrenchHoliday $holiday): string => $holiday->getFrenchLabel(), FrenchHoliday::cases());

        $this->assertCount(11, array_unique($frenchNames));
        foreach ($frenchNames as $frenchName) {
            $this->assertNotSame('', $frenchName);
        }
        $this->assertSame('Lundi de Pâques', FrenchHoliday::EasterMonday->getFrenchLabel());
        $this->assertSame('Noël', FrenchHoliday::Christmas->getFrenchLabel());
    }
}
