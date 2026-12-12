<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\ScheduleChangeDirection;
use App\Enum\ScheduleStateReason;
use App\Model\ManualClosure;
use App\Model\MapScheduleChange;
use App\Model\MapScheduleState;
use App\Service\MapScheduleStateDescriber;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MapScheduleStateDescriberTest extends TestCase
{
    private const array RULE_SUMMARIES = ['Jours fériés : fermé', 'Du lundi au vendredi : 08:00 à 18h'];

    /**
     * @return iterable<string, array{MapScheduleState, string, string}>
     */
    public static function descriptionProvider(): iterable
    {
        $friday = '2025-06-13 17:00';

        yield 'closed by a holiday rule, opens on monday' => [
            new MapScheduleState(false, ScheduleStateReason::DecidingTimeRule, 0, self::change('2025-06-16 08:00', ScheduleChangeDirection::Opening)),
            $friday,
            'Actuellement fermée, règle n° 1 (Jours fériés : fermé). Prochaine ouverture : lundi à 8h.',
        ];
        yield 'open, closes today after the last open minute' => [
            new MapScheduleState(true, ScheduleStateReason::DecidingTimeRule, 1, self::change('2025-06-13 18:01', ScheduleChangeDirection::Closing)),
            $friday,
            'Actuellement ouverte, règle n° 2 (Du lundi au vendredi : 08:00 à 18h). Prochaine fermeture : aujourd\'hui après 18h.',
        ];
        yield 'closing at midnight is the previous day after 23:59' => [
            new MapScheduleState(true, ScheduleStateReason::DecidingTimeRule, 1, self::change('2025-06-14 00:00', ScheduleChangeDirection::Closing)),
            $friday,
            'Actuellement ouverte, règle n° 2 (Du lundi au vendredi : 08:00 à 18h). Prochaine fermeture : aujourd\'hui après 23h59.',
        ];
        yield 'opening tomorrow' => [
            new MapScheduleState(false, ScheduleStateReason::NoApplicableTimeRule, null, self::change('2025-06-14 09:00', ScheduleChangeDirection::Opening)),
            $friday,
            'Actuellement fermée, aucune règle ne s\'applique à ce jour. Prochaine ouverture : samedi à 9h.',
        ];
        yield 'six days later shows the weekday only' => [
            new MapScheduleState(false, ScheduleStateReason::NoApplicableTimeRule, null, self::change('2025-06-19 09:00', ScheduleChangeDirection::Opening)),
            $friday,
            'Actuellement fermée, aucune règle ne s\'applique à ce jour. Prochaine ouverture : jeudi à 9h.',
        ];
        yield 'seven days later shows the weekday and the date' => [
            new MapScheduleState(false, ScheduleStateReason::NoApplicableTimeRule, null, self::change('2025-06-20 09:00', ScheduleChangeDirection::Opening)),
            $friday,
            'Actuellement fermée, aucune règle ne s\'applique à ce jour. Prochaine ouverture : vendredi 20/06/2025 à 9h.',
        ];
        yield 'closing far away shows the date of the last open minute' => [
            new MapScheduleState(true, ScheduleStateReason::DecidingTimeRule, 1, self::change('2025-07-01 00:00', ScheduleChangeDirection::Closing)),
            $friday,
            'Actuellement ouverte, règle n° 2 (Du lundi au vendredi : 08:00 à 18h). Prochaine fermeture : lundi 30/06/2025 après 23h59.',
        ];
        yield 'closing when the spring clocks jump is after the last minute before the jump' => [
            new MapScheduleState(true, ScheduleStateReason::NoApplicableTimeRule, null, self::change('2026-03-29 03:00', ScheduleChangeDirection::Closing)),
            '2026-03-29 01:00',
            'Actuellement ouverte, aucune règle ne s\'applique à ce jour. Prochaine fermeture : aujourd\'hui après 1h59.',
        ];
        yield 'map without rule' => [
            new MapScheduleState(true, ScheduleStateReason::NoTimeRule, null, null),
            $friday,
            'Actuellement ouverte, la carte n\'a aucune règle. Aucun changement prévu.',
        ];
        yield 'manual closure until manual reopening' => [
            new MapScheduleState(false, ScheduleStateReason::ManualClosure, null, null, self::manualClosure(null)),
            $friday,
            'Actuellement fermée manuellement, jusqu\'à réouverture.',
        ];
        yield 'manual closure until later today' => [
            new MapScheduleState(false, ScheduleStateReason::ManualClosure, null, null, self::manualClosure('2025-06-13 18:00')),
            $friday,
            'Actuellement fermée manuellement, jusqu\'à 18h aujourd\'hui.',
        ];
        yield 'manual closure until a day of the week' => [
            new MapScheduleState(false, ScheduleStateReason::ManualClosure, null, null, self::manualClosure('2025-06-17 08:00')),
            $friday,
            'Actuellement fermée manuellement, jusqu\'au mardi à 8h.',
        ];
        yield 'manual closure until a date more than a week away' => [
            new MapScheduleState(false, ScheduleStateReason::ManualClosure, null, null, self::manualClosure('2025-06-24 08:00')),
            $friday,
            'Actuellement fermée manuellement, jusqu\'au mardi 24/06/2025 à 8h.',
        ];
        yield 'rule that never changes' => [
            new MapScheduleState(false, ScheduleStateReason::DecidingTimeRule, 0, null),
            $friday,
            'Actuellement fermée, règle n° 1 (Jours fériés : fermé). Aucun changement prévu.',
        ];
    }

    #[DataProvider('descriptionProvider')]
    public function testDescribesTheStateAndTheNextChange(MapScheduleState $mapScheduleState, string $now, string $expectedDescription): void
    {
        $describer = new MapScheduleStateDescriber();

        $description = $describer->describe($mapScheduleState, self::RULE_SUMMARIES, self::parisInstant($now));

        $this->assertSame($expectedDescription, $description);
    }

    public function testRefusesToDescribeAManualClosureStateWithoutItsClosure(): void
    {
        $describer = new MapScheduleStateDescriber();

        $this->expectException(LogicException::class);

        $describer->describe(new MapScheduleState(false, ScheduleStateReason::ManualClosure, null, null), self::RULE_SUMMARIES, self::parisInstant('2025-06-13 17:00'));
    }

    /**
     * @return iterable<string, array{?DateTimeImmutable, string}>
     */
    public static function manualClosureEndProvider(): iterable
    {
        yield 'without end' => [null, "jusqu'à réouverture"];
        yield 'later today' => [self::parisInstant('2025-06-13 18:30'), "jusqu'à 18h30 aujourd'hui"];
        yield 'tomorrow' => [self::parisInstant('2025-06-14 00:00'), "jusqu'au samedi à 0h"];
    }

    #[DataProvider('manualClosureEndProvider')]
    public function testDescribesTheEndOfAManualClosure(?DateTimeImmutable $reopensAt, string $expectedDescription): void
    {
        $describer = new MapScheduleStateDescriber();

        $this->assertSame($expectedDescription, $describer->describeManualClosureEnd($reopensAt, self::parisInstant('2025-06-13 17:00')));
    }

    /**
     * @return iterable<string, array{?MapScheduleChange, string, string}>
     */
    public static function closedMapDescriptionProvider(): iterable
    {
        $saturday = '2025-06-14 10:00';

        yield 'opening later today' => [self::change('2025-06-14 14:00', ScheduleChangeDirection::Opening), $saturday, 'Carte fermée, réouverture aujourd\'hui à 14h'];
        yield 'opening on monday, two days later' => [self::change('2025-06-16 08:00', ScheduleChangeDirection::Opening), $saturday, 'Carte fermée, réouverture lundi à 8h'];
        yield 'opening ten days later shows the date' => [self::change('2025-06-24 09:30', ScheduleChangeDirection::Opening), $saturday, 'Carte fermée, réouverture mardi 24/06/2025 à 9h30'];
        yield 'no opening within a year' => [null, $saturday, 'Carte fermée'];
    }

    #[DataProvider('closedMapDescriptionProvider')]
    public function testDescribesAClosedMapWithItsNextOpening(?MapScheduleChange $nextChange, string $now, string $expectedDescription): void
    {
        $describer = new MapScheduleStateDescriber();

        $description = $describer->describeClosedMap($nextChange, self::parisInstant($now));

        $this->assertSame($expectedDescription, $description);
    }

    public function testRefusesToDescribeAClosedMapWhoseNextChangeIsAClosing(): void
    {
        $describer = new MapScheduleStateDescriber();

        $this->expectException(LogicException::class);

        $describer->describeClosedMap(self::change('2025-06-16 18:01', ScheduleChangeDirection::Closing), self::parisInstant('2025-06-14 10:00'));
    }

    private static function manualClosure(?string $reopensAt): ManualClosure
    {
        return new ManualClosure(self::parisInstant('2025-06-13 09:00'), null === $reopensAt ? null : self::parisInstant($reopensAt));
    }

    private static function change(string $changeAt, ScheduleChangeDirection $direction): MapScheduleChange
    {
        return new MapScheduleChange(self::parisInstant($changeAt), $direction);
    }

    private static function parisInstant(string $dateTime): DateTimeImmutable
    {
        return new DateTimeImmutable($dateTime, new DateTimeZone('Europe/Paris'));
    }
}
