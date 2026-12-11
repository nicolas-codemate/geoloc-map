<?php

declare(strict_types=1);

namespace App\Tests\Unit\Form\DataTransformer;

use App\Enum\FrenchDateFormat;
use App\Form\DataTransformer\DayListTransformer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;

class DayListTransformerTest extends TestCase
{
    /**
     * @return iterable<string, array{FrenchDateFormat, list<string>|null, string}>
     */
    public static function transformProvider(): iterable
    {
        yield 'annual dates are shown day first' => [FrenchDateFormat::DayAndMonth, ['05-01', '12-24'], '01/05, 24/12'];
        yield 'full dates are shown day first with the year' => [FrenchDateFormat::DayMonthAndYear, ['2025-12-24'], '24/12/2025'];
        yield 'no value is shown empty' => [FrenchDateFormat::DayAndMonth, null, ''];
        yield 'an empty list is shown empty' => [FrenchDateFormat::DayMonthAndYear, [], ''];
    }

    /**
     * @param list<string>|null $pivotDates
     */
    #[DataProvider('transformProvider')]
    public function testTransformShowsPivotDatesInFrench(FrenchDateFormat $frenchDateFormat, ?array $pivotDates, string $expectedText): void
    {
        $this->assertSame($expectedText, (new DayListTransformer($frenchDateFormat))->transform($pivotDates));
    }

    /**
     * @return iterable<string, array{FrenchDateFormat, string, list<string>}>
     */
    public static function acceptedTextProvider(): iterable
    {
        yield 'one annual date' => [FrenchDateFormat::DayAndMonth, '25/12', ['12-25']];
        yield 'annual dates with one digit and a comma' => [FrenchDateFormat::DayAndMonth, '1/5, 24/12', ['05-01', '12-24']];
        yield 'annual dates separated by spaces' => [FrenchDateFormat::DayAndMonth, '01/05 24/12', ['05-01', '12-24']];
        yield 'the 29 February without a year' => [FrenchDateFormat::DayAndMonth, '29/02', ['02-29']];
        yield 'one full date' => [FrenchDateFormat::DayMonthAndYear, '24/12/2026', ['2026-12-24']];
        yield 'a full date with one digit' => [FrenchDateFormat::DayMonthAndYear, '4/1/2026', ['2026-01-04']];
        yield 'the 29 February of a leap year' => [FrenchDateFormat::DayMonthAndYear, '29/02/2028', ['2028-02-29']];
        yield 'an empty annual field' => [FrenchDateFormat::DayAndMonth, '', []];
        yield 'an empty full date field' => [FrenchDateFormat::DayMonthAndYear, '', []];
    }

    /**
     * @param list<string> $expectedPivotDates
     */
    #[DataProvider('acceptedTextProvider')]
    public function testReverseTransformStoresFrenchDatesInThePivotFormat(FrenchDateFormat $frenchDateFormat, string $text, array $expectedPivotDates): void
    {
        $this->assertSame($expectedPivotDates, (new DayListTransformer($frenchDateFormat))->reverseTransform($text));
    }

    /**
     * @return iterable<string, array{FrenchDateFormat, string}>
     */
    public static function refusedFormatProvider(): iterable
    {
        yield 'annual date in the old month-first order' => [FrenchDateFormat::DayAndMonth, '05-01'];
        yield 'full date in the old year-first order' => [FrenchDateFormat::DayMonthAndYear, '2025-12-24'];
        yield 'annual date with a year' => [FrenchDateFormat::DayAndMonth, '25/12/2026'];
        yield 'full date without a year' => [FrenchDateFormat::DayMonthAndYear, '25/12'];
        yield 'annual date that is not a date' => [FrenchDateFormat::DayAndMonth, 'abc'];
        yield 'full date that is not a date' => [FrenchDateFormat::DayMonthAndYear, 'abc'];
        yield 'full date with a two-digit year' => [FrenchDateFormat::DayMonthAndYear, '25/12/26'];
        yield 'one refused date among accepted ones' => [FrenchDateFormat::DayAndMonth, '01/05, abc'];
    }

    #[DataProvider('refusedFormatProvider')]
    public function testReverseTransformRefusesATextThatIsNotAFrenchDate(FrenchDateFormat $frenchDateFormat, string $text): void
    {
        try {
            (new DayListTransformer($frenchDateFormat))->reverseTransform($text);
            $this->fail('The text should have been refused.');
        } catch (TransformationFailedException $transformationFailedException) {
            $this->assertNull($transformationFailedException->getInvalidMessage());
        }
    }

    /**
     * @return iterable<string, array{FrenchDateFormat, string, list<string>}>
     */
    public static function missingDateProvider(): iterable
    {
        yield 'annual dates that do not exist' => [FrenchDateFormat::DayAndMonth, '30/02, 31/04', ['02-30', '04-31']];
        yield 'an annual date with a month 13' => [FrenchDateFormat::DayAndMonth, '1/13', ['13-01']];
        yield 'full dates that do not exist' => [FrenchDateFormat::DayMonthAndYear, '29/02/2025, 31/04/2026', ['2025-02-29', '2026-04-31']];
    }

    /**
     * @param list<string> $expectedPivotDates
     */
    #[DataProvider('missingDateProvider')]
    public function testReverseTransformLeavesEveryDateThatDoesNotExistToTheValidation(FrenchDateFormat $frenchDateFormat, string $text, array $expectedPivotDates): void
    {
        $this->assertSame($expectedPivotDates, (new DayListTransformer($frenchDateFormat))->reverseTransform($text));
    }

    /**
     * @return iterable<string, array{FrenchDateFormat, string}>
     */
    public static function unicodeSpaceSeparatorProvider(): iterable
    {
        yield 'comma and no-break space' => [FrenchDateFormat::DayAndMonth, "01/05,\u{00A0}24/12"];
        yield 'no-break space alone' => [FrenchDateFormat::DayAndMonth, "01/05\u{00A0}24/12"];
        yield 'no-break space before the comma' => [FrenchDateFormat::DayAndMonth, "01/05\u{00A0}, 24/12"];
        yield 'narrow no-break space copied from a summary' => [FrenchDateFormat::DayAndMonth, "01/05\u{202F}, 24/12"];
        yield 'thin space' => [FrenchDateFormat::DayAndMonth, "01/05,\u{2009}24/12"];
        yield 'ideographic space' => [FrenchDateFormat::DayAndMonth, "01/05,\u{3000}24/12"];
        yield 'zero width no-break space' => [FrenchDateFormat::DayAndMonth, "01/05,\u{FEFF}24/12"];
        yield 'next line' => [FrenchDateFormat::DayAndMonth, "01/05,\u{0085}24/12"];
        yield 'mongolian vowel separator' => [FrenchDateFormat::DayAndMonth, "01/05,\u{180E}24/12"];
    }

    #[DataProvider('unicodeSpaceSeparatorProvider')]
    public function testReverseTransformSeparatesDatesWithTheUnicodeSpacesThePageAccepts(FrenchDateFormat $frenchDateFormat, string $text): void
    {
        $this->assertSame(['05-01', '12-24'], (new DayListTransformer($frenchDateFormat))->reverseTransform($text));
    }

    public function testReverseTransformSeparatesFullDatesWithANoBreakSpace(): void
    {
        $this->assertSame(
            ['2026-12-24', '2026-12-25'],
            (new DayListTransformer(FrenchDateFormat::DayMonthAndYear))->reverseTransform("24/12/2026,\u{00A0}25/12/2026"),
        );
    }
}
