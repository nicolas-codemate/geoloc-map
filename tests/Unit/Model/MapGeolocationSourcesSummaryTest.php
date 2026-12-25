<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Enum\MapGeolocationSourcesState;
use App\Model\MapGeolocationSourcesSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MapGeolocationSourcesSummaryTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, int, MapGeolocationSourcesState, string, string}>
     */
    public static function summaryProvider(): iterable
    {
        yield 'no object' => [0, 0, 0, MapGeolocationSourcesState::NoObject, 'Aucun objet', 'waiting'];
        yield 'one failing source' => [3, 1, 1, MapGeolocationSourcesState::Failing, '1 source en échec', 'failing'];
        yield 'several failing sources' => [3, 2, 0, MapGeolocationSourcesState::Failing, '2 sources en échec', 'failing'];
        yield 'a failing source wins over objects without position' => [2, 1, 1, MapGeolocationSourcesState::Failing, '1 source en échec', 'failing'];
        yield 'no object received a position' => [2, 0, 2, MapGeolocationSourcesState::NoPositionReceived, 'Aucune position reçue', 'waiting'];
        yield 'one object without position' => [3, 0, 1, MapGeolocationSourcesState::PartlyReceived, '1 objet sans position', 'waiting'];
        yield 'several objects without position' => [3, 0, 2, MapGeolocationSourcesState::PartlyReceived, '2 objets sans position', 'waiting'];
        yield 'every object received a position' => [2, 0, 0, MapGeolocationSourcesState::AllReceived, 'Positions reçues', 'receiving'];
    }

    #[DataProvider('summaryProvider')]
    public function testSummaryDeterminesItsStateAndItsWording(
        int $objectCount,
        int $failingCount,
        int $withoutPositionCount,
        MapGeolocationSourcesState $expectedState,
        string $expectedWording,
        string $expectedCssModifier,
    ): void {
        $summary = new MapGeolocationSourcesSummary($objectCount, $failingCount, $withoutPositionCount);

        $this->assertSame($expectedState, $summary->determineState());
        $this->assertSame($expectedWording, $summary->describeInFrench());
        $this->assertSame($expectedCssModifier, $summary->determineState()->getCssModifier());
    }
}
