<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Form\DataTransformer\FrenchTimeTransformer;
use App\Model\ManualClosureReopeningResult;
use App\Service\ManualClosureReopeningReader;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ManualClosureReopeningReaderTest extends TestCase
{
    private const string NOW = '2026-12-12 10:00:00';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function readableReopeningProvider(): iterable
    {
        yield 'date and time' => ['15/12/2026', '8h30', '2026-12-15 08:30'];
        yield 'time with a colon' => ['15/12/2026', '08:30', '2026-12-15 08:30'];
        yield 'hour only' => ['15/12/2026', '8', '2026-12-15 08:00'];
        yield 'time alone is today' => ['', '18h', '2026-12-12 18:00'];
        yield 'one minute after now' => ['12/12/2026', '10:01', '2026-12-12 10:01'];
        yield 'spaces around the values' => ['  15/12/2026 ', ' 8h30 ', '2026-12-15 08:30'];
        yield 'single digit day and month' => ['5/1/2027', '8h', '2027-01-05 08:00'];
    }

    #[DataProvider('readableReopeningProvider')]
    public function testItReadsTheTypedDateAndTime(string $typedDate, string $typedTime, string $expectedReopeningAt): void
    {
        $reopeningResult = $this->readAtNow($typedDate, $typedTime);

        $this->assertFalse($reopeningResult->isRefused());
        $this->assertNotNull($reopeningResult->reopensAt);
        $this->assertSame($expectedReopeningAt, $reopeningResult->reopensAt->format('Y-m-d H:i'));
        $this->assertSame('Europe/Paris', $reopeningResult->reopensAt->getTimezone()->getName());
        $this->assertNull($reopeningResult->refusalMessage);
        $this->assertNull($reopeningResult->refusedFieldName);
    }

    public function testItGivesNoEndWhenBothFieldsAreEmpty(): void
    {
        foreach ([['', ''], ['  ', "\t"]] as [$typedDate, $typedTime]) {
            $reopeningResult = $this->readAtNow($typedDate, $typedTime);

            $this->assertFalse($reopeningResult->isRefused());
            $this->assertNull($reopeningResult->reopensAt);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function refusedReopeningProvider(): iterable
    {
        yield 'date not readable' => ['demain', '8h', 'Saisissez une date comme 15/12/2026.', 'reopensOnDate'];
        yield 'date without the year' => ['15/12', '8h', 'Saisissez une date comme 15/12/2026.', 'reopensOnDate'];
        yield 'date written with dashes' => ['2026-12-15', '8h', 'Saisissez une date comme 15/12/2026.', 'reopensOnDate'];
        yield 'date that does not exist' => ['31/02/2027', '8h', "Le 31/02/2027 n'existe pas.", 'reopensOnDate'];
        yield 'month thirteen' => ['01/13/2027', '8h', "Le 01/13/2027 n'existe pas.", 'reopensOnDate'];
        yield 'time not readable' => ['15/12/2026', 'matin', 'Saisissez une heure comme 8h, 8h30 ou 08:30.', 'reopensAtTime'];
        yield 'hour above 23' => ['15/12/2026', '25h', 'Saisissez une heure comme 8h, 8h30 ou 08:30.', 'reopensAtTime'];
        yield 'time alone not readable' => ['', 'matin', 'Saisissez une heure comme 8h, 8h30 ou 08:30.', 'reopensAtTime'];
        yield 'date without time' => ['15/12/2026', '', "Saisissez aussi l'heure de réouverture.", 'reopensAtTime'];
        yield 'date in the past' => ['11/12/2026', '8h', 'Choisissez une réouverture à venir.', 'reopensOnDate'];
        yield 'now exactly' => ['12/12/2026', '10h', 'Choisissez une réouverture à venir.', 'reopensOnDate'];
        yield 'time already passed today' => ['', '9h', 'Choisissez une réouverture à venir.', 'reopensAtTime'];
        yield 'time skipped when the clocks go forward' => ['28/03/2027', '2h30', "L'heure 2h30 n'existe pas le 28/03/2027 (changement d'heure).", 'reopensAtTime'];
    }

    #[DataProvider('refusedReopeningProvider')]
    public function testItRefusesAnUnusableEndWithTheMessageOfTheFieldToCorrect(string $typedDate, string $typedTime, string $expectedMessage, string $expectedFieldName): void
    {
        $reopeningResult = $this->readAtNow($typedDate, $typedTime);

        $this->assertTrue($reopeningResult->isRefused());
        $this->assertNull($reopeningResult->reopensAt);
        $this->assertSame($expectedMessage, $reopeningResult->refusalMessage);
        $this->assertSame($expectedFieldName, $reopeningResult->refusedFieldName);
    }

    public function testTheDateIsCheckedBeforeTheTime(): void
    {
        $reopeningResult = $this->readAtNow('demain', 'matin');

        $this->assertSame('reopensOnDate', $reopeningResult->refusedFieldName);
    }

    public function testTheEndIsReadInTheDefaultZoneWhateverTheZoneOfTheClock(): void
    {
        $nowInTokyo = new DateTimeImmutable('2026-12-12 18:00:00', new DateTimeZone('Asia/Tokyo'));

        $reopeningResult = $this->buildReader()->read('12/12/2026', '10h', $nowInTokyo);

        $this->assertTrue($reopeningResult->isRefused());

        $reopeningResult = $this->buildReader()->read('12/12/2026', '11h', $nowInTokyo);

        $this->assertNotNull($reopeningResult->reopensAt);
        $this->assertSame('2026-12-12T11:00:00+01:00', $reopeningResult->reopensAt->format('c'));
    }

    /**
     * @return iterable<string, array{DateTimeImmutable, string, string}>
     */
    public static function clockInAnotherZoneProvider(): iterable
    {
        yield 'clock with a bare UTC offset' => [new DateTimeImmutable('2026-12-12T23:30:00+00:00'), '8h', '2026-12-13T08:00:00+01:00'];
        yield 'clock in the UTC zone' => [new DateTimeImmutable('2026-12-12 23:30:00', new DateTimeZone('UTC')), '23h45', '2026-12-13T23:45:00+01:00'];
    }

    #[DataProvider('clockInAnotherZoneProvider')]
    public function testATimeAloneIsOnTheDayOfTheDefaultZoneWhateverTheZoneOfTheClock(DateTimeImmutable $now, string $typedTime, string $expectedReopeningAt): void
    {
        $reopeningResult = $this->buildReader()->read('', $typedTime, $now);

        $this->assertNotNull($reopeningResult->reopensAt);
        $this->assertSame($expectedReopeningAt, $reopeningResult->reopensAt->format('c'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function timeRepeatedWhenTheClocksGoBackProvider(): iterable
    {
        yield 'half past two is the first pass' => ['31/10/2027', '2h30', '2027-10-31T02:30:00+02:00'];
        yield 'two o clock is the first pass' => ['31/10/2027', '2h', '2027-10-31T02:00:00+02:00'];
        yield 'before the repeated hour' => ['31/10/2027', '1h59', '2027-10-31T01:59:00+02:00'];
        yield 'three o clock is after the change' => ['31/10/2027', '3h', '2027-10-31T03:00:00+01:00'];
    }

    #[DataProvider('timeRepeatedWhenTheClocksGoBackProvider')]
    public function testATimeRepeatedWhenTheClocksGoBackDesignatesItsFirstPass(string $typedDate, string $typedTime, string $expectedReopeningAt): void
    {
        $reopeningResult = $this->readAtNow($typedDate, $typedTime);

        $this->assertFalse($reopeningResult->isRefused());
        $this->assertNotNull($reopeningResult->reopensAt);
        $this->assertSame($expectedReopeningAt, $reopeningResult->reopensAt->format('c'));
        $this->assertSame('Europe/Paris', $reopeningResult->reopensAt->getTimezone()->getName());
    }

    public function testTheFirstPassOfTheRepeatedHourIsReadBeforeItHappens(): void
    {
        $now = new DateTimeImmutable('2026-10-24 12:00:00', new DateTimeZone('Europe/Paris'));

        $reopeningResult = $this->buildReader()->read('25/10/2026', '2h30', $now);

        $this->assertNotNull($reopeningResult->reopensAt);
        $this->assertSame('2026-10-25T02:30:00+02:00', $reopeningResult->reopensAt->format('c'));
    }

    public function testTheSecondPassOfTheRepeatedHourIsReadOnceTheFirstPassIsPast(): void
    {
        $nowAfterTheFirstTwoThirty = new DateTimeImmutable('2026-10-25T00:45:00+00:00');

        $reopeningResult = $this->buildReader()->read('25/10/2026', '2h30', $nowAfterTheFirstTwoThirty);

        $this->assertNotNull($reopeningResult->reopensAt);
        $this->assertSame('2026-10-25T02:30:00+01:00', $reopeningResult->reopensAt->format('c'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function timeAheadInTheSecondPassProvider(): iterable
    {
        yield 'time alone' => ['', '2h30'];
        yield 'date and time' => ['25/10/2026', '2h30'];
    }

    #[DataProvider('timeAheadInTheSecondPassProvider')]
    public function testATimeStillAheadInTheSecondPassOfTheRepeatedHourIsRead(string $typedDate, string $typedTime): void
    {
        $nowAtTenPastTwoOnTheSecondPass = new DateTimeImmutable('2026-10-25T01:10:00+00:00');

        $reopeningResult = $this->buildReader()->read($typedDate, $typedTime, $nowAtTenPastTwoOnTheSecondPass);

        $this->assertNotNull($reopeningResult->reopensAt);
        $this->assertSame('2026-10-25T02:30:00+01:00', $reopeningResult->reopensAt->format('c'));
    }

    public function testATimePastOnBothPassesOfTheRepeatedHourIsRefused(): void
    {
        $nowAfterTheSecondTwoThirty = new DateTimeImmutable('2026-10-25T01:45:00+00:00');

        $reopeningResult = $this->buildReader()->read('25/10/2026', '2h30', $nowAfterTheSecondTwoThirty);

        $this->assertTrue($reopeningResult->isRefused());
        $this->assertSame('Choisissez une réouverture à venir.', $reopeningResult->refusalMessage);
        $this->assertSame('reopensOnDate', $reopeningResult->refusedFieldName);
    }

    private function readAtNow(string $typedDate, string $typedTime): ManualClosureReopeningResult
    {
        return $this->buildReader()->read($typedDate, $typedTime, new DateTimeImmutable(self::NOW, new DateTimeZone('Europe/Paris')));
    }

    private function buildReader(): ManualClosureReopeningReader
    {
        return new ManualClosureReopeningReader(new FrenchTimeTransformer());
    }
}
