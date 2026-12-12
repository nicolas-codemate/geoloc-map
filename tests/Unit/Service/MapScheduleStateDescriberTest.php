<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\ScheduleChangeDirection;
use App\Enum\ScheduleStateReason;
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
    private const array RULE_SUMMARIES = ['Jours fériés : fermé', 'Du lundi au vendredi : 08:00 à 18:00'];

    /**
     * @return iterable<string, array{MapScheduleState, string, string}>
     */
    public static function descriptionProvider(): iterable
    {
        $friday = '2025-06-13 17:00';

        yield 'closed by a holiday rule, opens on monday' => [
            new MapScheduleState(false, ScheduleStateReason::DecidingTimeRule, 0, self::change('2025-06-16 08:00', ScheduleChangeDirection::Opening)),
            $friday,
            'Actuellement fermée, règle n° 1 (Jours fériés : fermé). Prochaine ouverture : lundi à 08:00.',
        ];
        yield 'open, closes today after the last open minute' => [
            new MapScheduleState(true, ScheduleStateReason::DecidingTimeRule, 1, self::change('2025-06-13 18:01', ScheduleChangeDirection::Closing)),
            $friday,
            'Actuellement ouverte, règle n° 2 (Du lundi au vendredi : 08:00 à 18:00). Prochaine fermeture : aujourd\'hui après 18:00.',
        ];
        yield 'closing at midnight is the previous day after 23:59' => [
            new MapScheduleState(true, ScheduleStateReason::DecidingTimeRule, 1, self::change('2025-06-14 00:00', ScheduleChangeDirection::Closing)),
            $friday,
            'Actuellement ouverte, règle n° 2 (Du lundi au vendredi : 08:00 à 18:00). Prochaine fermeture : aujourd\'hui après 23:59.',
        ];
        yield 'opening tomorrow' => [
            new MapScheduleState(false, ScheduleStateReason::NoApplicableTimeRule, null, self::change('2025-06-14 09:00', ScheduleChangeDirection::Opening)),
            $friday,
            'Actuellement fermée, aucune règle ne s\'applique à ce jour. Prochaine ouverture : samedi à 09:00.',
        ];
        yield 'six days later shows the weekday only' => [
            new MapScheduleState(false, ScheduleStateReason::NoApplicableTimeRule, null, self::change('2025-06-19 09:00', ScheduleChangeDirection::Opening)),
            $friday,
            'Actuellement fermée, aucune règle ne s\'applique à ce jour. Prochaine ouverture : jeudi à 09:00.',
        ];
        yield 'seven days later shows the weekday and the date' => [
            new MapScheduleState(false, ScheduleStateReason::NoApplicableTimeRule, null, self::change('2025-06-20 09:00', ScheduleChangeDirection::Opening)),
            $friday,
            'Actuellement fermée, aucune règle ne s\'applique à ce jour. Prochaine ouverture : vendredi 20/06/2025 à 09:00.',
        ];
        yield 'closing far away shows the date of the last open minute' => [
            new MapScheduleState(true, ScheduleStateReason::DecidingTimeRule, 1, self::change('2025-07-01 00:00', ScheduleChangeDirection::Closing)),
            $friday,
            'Actuellement ouverte, règle n° 2 (Du lundi au vendredi : 08:00 à 18:00). Prochaine fermeture : lundi 30/06/2025 après 23:59.',
        ];
        yield 'closing when the spring clocks jump is after the last minute before the jump' => [
            new MapScheduleState(true, ScheduleStateReason::NoApplicableTimeRule, null, self::change('2026-03-29 03:00', ScheduleChangeDirection::Closing)),
            '2026-03-29 01:00',
            'Actuellement ouverte, aucune règle ne s\'applique à ce jour. Prochaine fermeture : aujourd\'hui après 01:59.',
        ];
        yield 'map without rule' => [
            new MapScheduleState(true, ScheduleStateReason::NoTimeRule, null, null),
            $friday,
            'Actuellement ouverte, la carte n\'a aucune règle. Aucun changement prévu.',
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

    /**
     * @return iterable<string, array{?MapScheduleChange, string, string}>
     */
    public static function closedMapDescriptionProvider(): iterable
    {
        $saturday = '2025-06-14 10:00';

        yield 'opening later today' => [self::change('2025-06-14 14:00', ScheduleChangeDirection::Opening), $saturday, 'Carte fermée, réouverture aujourd\'hui à 14:00'];
        yield 'opening on monday, two days later' => [self::change('2025-06-16 08:00', ScheduleChangeDirection::Opening), $saturday, 'Carte fermée, réouverture lundi à 08:00'];
        yield 'opening ten days later shows the date' => [self::change('2025-06-24 09:30', ScheduleChangeDirection::Opening), $saturday, 'Carte fermée, réouverture mardi 24/06/2025 à 09:30'];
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

    private static function change(string $changeAt, ScheduleChangeDirection $direction): MapScheduleChange
    {
        return new MapScheduleChange(self::parisInstant($changeAt), $direction);
    }

    private static function parisInstant(string $dateTime): DateTimeImmutable
    {
        return new DateTimeImmutable($dateTime, new DateTimeZone('Europe/Paris'));
    }
}
