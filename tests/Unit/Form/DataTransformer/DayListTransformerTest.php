<?php

declare(strict_types=1);

namespace App\Tests\Unit\Form\DataTransformer;

use App\Form\DataTransformer\DayListTransformer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;

class DayListTransformerTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>|null, string}>
     */
    public static function transformProvider(): iterable
    {
        yield 'annual dates are shown day first' => [['05-01', '12-24'], '01/05, 24/12'];
        yield 'precise dates are shown day first with the year' => [['2025-12-24'], '24/12/2025'];
        yield 'annual and precise dates are mixed' => [['05-01', '2025-12-24'], '01/05, 24/12/2025'];
        yield 'dates saved in another order are shown annual first, then chronological' => [['2026-01-02', '12-24', '2025-12-24', '05-01'], '01/05, 24/12, 24/12/2025, 02/01/2026'];
        yield 'a repeated date is shown once' => [['05-01', '05-01'], '01/05'];
        yield 'no value is shown empty' => [null, ''];
        yield 'an empty list is shown empty' => [[], ''];
    }

    /**
     * @param list<string>|null $pivotDates
     */
    #[DataProvider('transformProvider')]
    public function testTransformShowsPivotDatesInFrench(?array $pivotDates, string $expectedText): void
    {
        $this->assertSame($expectedText, (new DayListTransformer())->transform($pivotDates));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function acceptedTextProvider(): iterable
    {
        yield 'one annual date' => ['25/12', ['12-25']];
        yield 'annual dates with one digit and a comma' => ['1/5, 24/12', ['05-01', '12-24']];
        yield 'annual dates separated by spaces' => ['01/05 24/12', ['05-01', '12-24']];
        yield 'the 29 February without a year' => ['29/02', ['02-29']];
        yield 'one precise date' => ['24/12/2026', ['2026-12-24']];
        yield 'a precise date with one digit' => ['4/1/2026', ['2026-01-04']];
        yield 'the 29 February of a leap year' => ['29/02/2028', ['2028-02-29']];
        yield 'an empty field' => ['', []];
        yield 'precise dates separated by a no-break space' => ["24/12/2026,\u{00A0}25/12/2026", ['2026-12-24', '2026-12-25']];
        yield 'annual dates that do not exist are left to the validation' => ['30/02, 31/04', ['02-30', '04-31']];
        yield 'an annual date with a month 13 is left to the validation' => ['1/13', ['13-01']];
        yield 'precise dates that do not exist are left to the validation' => ['29/02/2025, 31/04/2026', ['2025-02-29', '2026-04-31']];
        yield 'mixed formats are saved annual first, then precise' => ['24/12/2025, 24/12, 01/05', ['05-01', '12-24', '2025-12-24']];
        yield 'each kind is saved in chronological order' => ['02/01/2026, 24/12/2025, 25/12, 01/05', ['05-01', '12-25', '2025-12-24', '2026-01-02']];
        yield 'a repeated date is saved once' => ['24/12, 24/12, 4/1/2026, 04/01/2026', ['12-24', '2026-01-04']];
        yield 'the same day with and without a year are two dates' => ['24/12, 24/12/2025', ['12-24', '2025-12-24']];
    }

    /**
     * @param list<string> $expectedPivotDates
     */
    #[DataProvider('acceptedTextProvider')]
    public function testReverseTransformStoresFrenchDatesInThePivotFormat(string $text, array $expectedPivotDates): void
    {
        $this->assertSame($expectedPivotDates, (new DayListTransformer())->reverseTransform($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedFormatProvider(): iterable
    {
        yield 'annual date in the old month-first order' => ['05-01'];
        yield 'precise date in the old year-first order' => ['2025-12-24'];
        yield 'a date that is not a date' => ['abc'];
        yield 'precise date with a two-digit year' => ['25/12/26'];
        yield 'one refused date among accepted ones' => ['01/05, abc'];
    }

    #[DataProvider('refusedFormatProvider')]
    public function testReverseTransformRefusesATextThatIsNotAFrenchDate(string $text): void
    {
        try {
            (new DayListTransformer())->reverseTransform($text);
            $this->fail('The text should have been refused.');
        } catch (TransformationFailedException $transformationFailedException) {
            $this->assertNull($transformationFailedException->getInvalidMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unicodeSpaceSeparatorProvider(): iterable
    {
        yield 'comma and no-break space' => ["01/05,\u{00A0}24/12"];
        yield 'no-break space alone' => ["01/05\u{00A0}24/12"];
        yield 'no-break space before the comma' => ["01/05\u{00A0}, 24/12"];
        yield 'narrow no-break space copied from a summary' => ["01/05\u{202F}, 24/12"];
        yield 'thin space' => ["01/05,\u{2009}24/12"];
        yield 'ideographic space' => ["01/05,\u{3000}24/12"];
        yield 'zero width no-break space' => ["01/05,\u{FEFF}24/12"];
        yield 'next line' => ["01/05,\u{0085}24/12"];
        yield 'mongolian vowel separator' => ["01/05,\u{180E}24/12"];
    }

    #[DataProvider('unicodeSpaceSeparatorProvider')]
    public function testReverseTransformSeparatesDatesWithTheUnicodeSpacesThePageAccepts(string $text): void
    {
        $this->assertSame(['05-01', '12-24'], (new DayListTransformer())->reverseTransform($text));
    }
}
