<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\TimeRuleMode;
use App\Service\TimeRuleSummaryFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TimeRuleSummaryFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, TimeRuleMode, list<array{startTime: string, endTime: string}>, string}>
     */
    public static function summaryProvider(): iterable
    {
        $morningAndAfternoon = [
            ['startTime' => '08:00', 'endTime' => '12:00'],
            ['startTime' => '14:00', 'endTime' => '18:00'],
        ];

        yield 'ticket example with slots' => [
            ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
            TimeRuleMode::TimeSlots,
            $morningAndAfternoon,
            'Du lundi au vendredi : 8h à 12h et 14h à 18h',
        ];
        yield 'ticket example with holidays' => [['french_holidays'], TimeRuleMode::ClosedAllDay, [], 'Jours fériés : fermé'];
        yield 'the eleven holiday keywords read as all holidays' => [
            ['new_year', 'easter_monday', 'labor_day', 'victory_day', 'ascension', 'whit_monday', 'bastille_day', 'assumption', 'all_saints', 'armistice', 'christmas'],
            TimeRuleMode::ClosedAllDay,
            [],
            'Jours fériés : fermé',
        ];
        yield 'ten holiday keywords keep their names' => [
            ['new_year', 'easter_monday', 'labor_day', 'victory_day', 'ascension', 'whit_monday', 'bastille_day', 'assumption', 'all_saints', 'armistice'],
            TimeRuleMode::ClosedAllDay,
            [],
            "Jour de l'an, Lundi de Pâques, Fête du Travail, Victoire 1945, Ascension, Lundi de Pentecôte, Fête nationale, Assomption, Toussaint et Armistice 1918 : fermé",
        ];
        yield 'one slot' => [['Saturday'], TimeRuleMode::TimeSlots, [['startTime' => '09:00', 'endTime' => '12:30']], 'Samedi : 9h à 12h30'];
        yield 'open all day' => [['Sunday'], TimeRuleMode::OpenAllDay, [], 'Dimanche : ouvert toute la journée'];
        yield 'every weekday' => [
            ['Sunday', 'Saturday', 'Friday', 'Thursday', 'Wednesday', 'Tuesday', 'Monday'],
            TimeRuleMode::OpenAllDay,
            [],
            'Tous les jours : ouvert toute la journée',
        ];
        yield 'two consecutive weekdays are listed' => [['Monday', 'Tuesday'], TimeRuleMode::ClosedAllDay, [], 'Lundi et mardi : fermé'];
        yield 'weekdays given in any order are sorted' => [['Friday', 'Monday', 'Wednesday'], TimeRuleMode::ClosedAllDay, [], 'Lundi, mercredi et vendredi : fermé'];
        yield 'a range and a lone day' => [['Monday', 'Tuesday', 'Wednesday', 'Friday'], TimeRuleMode::ClosedAllDay, [], 'Du lundi au mercredi et vendredi : fermé'];
        yield 'lowercase weekday is normalized' => [['monday'], TimeRuleMode::ClosedAllDay, [], 'Lundi : fermé'];
        yield 'holiday keywords use their French name' => [['christmas', 'easter_monday'], TimeRuleMode::ClosedAllDay, [], 'Lundi de Pâques et Noël : fermé'];
        yield 'annual and full dates' => [['12-24', '2025-12-24'], TimeRuleMode::ClosedAllDay, [], '24/12 et 24/12/2025 : fermé'];
        yield 'all kinds of days' => [
            ['2025-12-24', '05-01', 'labor_day', 'french_holidays', 'Saturday', 'Sunday'],
            TimeRuleMode::ClosedAllDay,
            [],
            'Samedi, dimanche, jours fériés, Fête du Travail, 01/05 et 24/12/2025 : fermé',
        ];
        yield 'unparseable day is shown as is' => [['Monday', 'someday'], TimeRuleMode::ClosedAllDay, [], 'Lundi et someday : fermé'];
    }

    /**
     * @param list<string> $pivotDays
     * @param list<array{startTime: string, endTime: string}> $timeSlots
     */
    #[DataProvider('summaryProvider')]
    public function testSummarize(array $pivotDays, TimeRuleMode $mode, array $timeSlots, string $expectedSummary): void
    {
        $this->assertSame($expectedSummary, (new TimeRuleSummaryFormatter())->summarize($pivotDays, $mode, $timeSlots));
    }
}
