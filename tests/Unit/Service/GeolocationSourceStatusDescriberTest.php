<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\GeolocationSourceFailure;
use App\Enum\GeolocationSourceState;
use App\Model\Coordinates;
use App\Model\GeolocationSourceStatus;
use App\Model\SourceStateTextSegment;
use App\Service\GeolocationSourceStatusDescriber;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;

class GeolocationSourceStatusDescriberTest extends TestCase
{
    private const string NOW = '2026-03-10 12:00:00';

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function elapsedTimeProvider(): iterable
    {
        yield 'no time at all' => [0, "moins d'une minute"];
        yield 'one second before a minute' => [59, "moins d'une minute"];
        yield 'one minute' => [60, '1 min'];
        yield 'twelve minutes and a half' => [750, '12 min'];
        yield 'one second before an hour' => [3599, '59 min'];
        yield 'one hour' => [3600, '1 h'];
        yield 'two hours and a half' => [9000, '2 h'];
        yield 'one second before a day' => [86399, '23 h'];
        yield 'one day' => [86400, '1 j'];
        yield 'three days and a half' => [302400, '3 j'];
    }

    #[DataProvider('elapsedTimeProvider')]
    public function testElapsedTimeIsRoundedDownToTheLargestWholeUnit(int $elapsedSeconds, string $expectedText): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $since = $now->modify(sprintf('-%d seconds', $elapsedSeconds));

        $this->assertSame($expectedText, (new GeolocationSourceStatusDescriber())->describeElapsedTimeInFrench($since, $now));
    }

    public function testASinceInTheFutureIsShownAsLessThanAMinute(): void
    {
        $now = new DateTimeImmutable(self::NOW);

        $this->assertSame("moins d'une minute", (new GeolocationSourceStatusDescriber())->describeElapsedTimeInFrench($now->modify('+5 minutes'), $now));
    }

    /**
     * @return iterable<string, array{?GeolocationSourceStatus, GeolocationSourceState, string}>
     */
    public static function statusProvider(): iterable
    {
        yield 'no entry in the pool' => [null, GeolocationSourceState::NoPositionReceived, 'Aucune position reçue'];
        yield 'entry without any position' => [GeolocationSourceStatus::noPositionReceived(), GeolocationSourceState::NoPositionReceived, 'Aucune position reçue'];
        yield 'position received three minutes ago' => [
            GeolocationSourceStatus::noPositionReceived()->withReceivedPosition(self::positionReceivedSecondsAgo(180)),
            GeolocationSourceState::Receiving,
            'Position reçue il y a 3 min',
        ];
        yield 'unreachable since twelve minutes' => [
            GeolocationSourceStatus::noPositionReceived()->withFailure(self::instantSecondsAgo(720), GeolocationSourceFailure::Unreachable, null),
            GeolocationSourceState::Failing,
            'Injoignable depuis 12 min',
        ];
        yield 'http 401 since twelve minutes' => [
            GeolocationSourceStatus::noPositionReceived()->withFailure(self::instantSecondsAgo(720), GeolocationSourceFailure::HttpStatus, 401),
            GeolocationSourceState::Failing,
            'Statut HTTP 401 depuis 12 min',
        ];
        yield 'failing with an older position' => [
            GeolocationSourceStatus::noPositionReceived()
                ->withReceivedPosition(self::positionReceivedSecondsAgo(7200))
                ->withFailure(self::instantSecondsAgo(720), GeolocationSourceFailure::UnreadableResponse, null),
            GeolocationSourceState::Failing,
            'Réponse illisible depuis 12 min, dernière position il y a 2 h',
        ];
    }

    #[DataProvider('statusProvider')]
    public function testStatusIsDescribedInFrenchWithItsState(?GeolocationSourceStatus $status, GeolocationSourceState $expectedState, string $expectedText): void
    {
        $describer = new GeolocationSourceStatusDescriber();
        $now = new DateTimeImmutable(self::NOW);

        $segmentTexts = array_map(
            static fn (SourceStateTextSegment $segment): string => $segment->text,
            $describer->describeInFrenchSegments($status, $now),
        );

        $this->assertSame($expectedState, $describer->determineState($status));
        $this->assertSame($expectedText, implode('', $segmentTexts));
    }

    /**
     * @return iterable<string, array{?GeolocationSourceStatus, list<array{string, int|null}>}>
     */
    public static function segmentsProvider(): iterable
    {
        yield 'no entry in the pool' => [null, [['Aucune position reçue', null]]];
        yield 'position received three minutes ago' => [
            GeolocationSourceStatus::noPositionReceived()->withReceivedPosition(self::positionReceivedSecondsAgo(180)),
            [['Position reçue il y a ', null], ['3 min', 180]],
        ];
        yield 'unreachable since twelve minutes' => [
            GeolocationSourceStatus::noPositionReceived()->withFailure(self::instantSecondsAgo(720), GeolocationSourceFailure::Unreachable, null),
            [['Injoignable depuis ', null], ['12 min', 720]],
        ];
        yield 'failing with an older position' => [
            GeolocationSourceStatus::noPositionReceived()
                ->withReceivedPosition(self::positionReceivedSecondsAgo(7200))
                ->withFailure(self::instantSecondsAgo(720), GeolocationSourceFailure::UnreadableResponse, null),
            [['Réponse illisible depuis ', null], ['12 min', 720], [', dernière position il y a ', null], ['2 h', 7200]],
        ];
    }

    /**
     * @param list<array{string, int|null}> $expectedSegments text and seconds elapsed before NOW, null when the segment is not a duration
     */
    #[DataProvider('segmentsProvider')]
    public function testEachDurationIsItsOwnSegmentWithTheInstantItCountsFrom(?GeolocationSourceStatus $status, array $expectedSegments): void
    {
        $now = new DateTimeImmutable(self::NOW);

        $segments = (new GeolocationSourceStatusDescriber())->describeInFrenchSegments($status, $now);

        $describedSegments = array_map(
            static fn (SourceStateTextSegment $segment): array => [$segment->text, null === $segment->elapsedSince ? null : $now->getTimestamp() - $segment->elapsedSince->getTimestamp()],
            $segments,
        );
        $this->assertSame($expectedSegments, $describedSegments);
    }

    public function testEveryStateHasACssModifier(): void
    {
        $this->assertSame('waiting', GeolocationSourceState::NoPositionReceived->getCssModifier());
        $this->assertSame('receiving', GeolocationSourceState::Receiving->getCssModifier());
        $this->assertSame('failing', GeolocationSourceState::Failing->getCssModifier());
    }

    private static function instantSecondsAgo(int $seconds): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::NOW))->modify(sprintf('-%d seconds', $seconds));
    }

    private static function positionReceivedSecondsAgo(int $seconds): Coordinates
    {
        return new Coordinates(48.1, 2.1, DatePoint::createFromInterface(self::instantSecondsAgo($seconds)));
    }
}
