<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validator;

use App\Validator\TimeRuleDaysRequirements;
use App\Validator\TimeSlotsRequirements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class TimeRuleConstraintsTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()->getValidator();
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function pivotDaysProvider(): iterable
    {
        yield 'every kind of day' => [['Wednesday', 'french_holidays', 'easter_monday', '02-29', '2025-12-24'], []];
        yield 'lowercase weekday' => [['monday'], []];
        yield 'uppercase holiday keyword' => [['LABOR_DAY'], []];
        yield 'no day' => [[], ['Choisissez au moins un jour pour cette règle.']];
        yield 'unknown day' => [['someday'], ['« someday » n\'est pas un jour reconnu.']];
        yield 'annual 30 February' => [['02-30'], ['La date annuelle « 02-30 » n\'existe pas.']];
        yield 'annual month 13' => [['13-01'], ['La date annuelle « 13-01 » n\'existe pas.']];
        yield 'full 29 February of a regular year' => [['2025-02-29'], ['La date « 2025-02-29 » n\'existe pas.']];
        yield 'full 30 February' => [['2025-02-30'], ['La date « 2025-02-30 » n\'existe pas.']];
        yield 'one message per wrong day' => [['02-30', 'Monday', 'abc'], ['La date annuelle « 02-30 » n\'existe pas.', '« abc » n\'est pas un jour reconnu.']];
        yield 'day that is not a string' => [[12], ['Chaque jour doit être une chaîne de caractères.']];
        yield 'not a list' => ['Monday', ['Les jours doivent être une liste.']];
    }

    /**
     * @param list<string> $expectedMessages
     */
    #[DataProvider('pivotDaysProvider')]
    public function testDaysRequirementsApplyToRawPivotValues(mixed $pivotDays, array $expectedMessages): void
    {
        $this->assertSame($expectedMessages, $this->collectMessages($pivotDays, new TimeRuleDaysRequirements()));
    }

    public function testDaysRequirementsOfTheFormQuoteEveryMissingDateAsTypedInTheForm(): void
    {
        $this->assertSame(
            [
                "La date annuelle «\u{202F}30/02\u{202F}» n'existe pas.",
                "La date annuelle «\u{202F}31/04\u{202F}» n'existe pas.",
                "La date «\u{202F}29/02/2025\u{202F}» n'existe pas.",
                "«\u{202F}someday\u{202F}» n'est pas un jour reconnu.",
            ],
            $this->collectMessages(['Monday', '02-30', '04-31', '2025-02-29', 'someday'], new TimeRuleDaysRequirements(showsDatesInFrench: true)),
        );
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function pivotTimeSlotsProvider(): iterable
    {
        $slot = static fn (string $startTime, string $endTime): array => ['startTime' => $startTime, 'endTime' => $endTime];

        yield 'not applicable to an open or closed rule' => [null, []];
        yield 'one slot' => [[$slot('08:00', '12:00')], []];
        yield 'two slots' => [[$slot('08:00', '12:00'), $slot('14:00', '18:00')], []];
        yield 'slots entered in reverse order' => [[$slot('14:00', '18:00'), $slot('08:00', '12:00')], []];
        yield 'whole day' => [[$slot('00:00', '23:59')], []];
        yield 'no slot' => [[], ['Ajoutez au moins un créneau horaire.']];
        yield 'empty start' => [[$slot('', '12:00')], ['Chaque créneau a besoin d\'un début et d\'une fin.']];
        yield 'empty end' => [[$slot('08:00', '')], ['Chaque créneau a besoin d\'un début et d\'une fin.']];
        yield 'slot without keys' => [[[]], ['Chaque créneau a besoin d\'un début et d\'une fin.']];
        yield 'hour 24' => [[$slot('08:00', '24:00')], ['L\'heure « 24:00 » doit être au format HH:MM, de 00:00 à 23:59.']];
        yield 'minutes 60' => [[$slot('08:60', '12:00')], ['L\'heure « 08:60 » doit être au format HH:MM, de 00:00 à 23:59.']];
        yield 'hour without leading zero' => [[$slot('8:00', '12:00')], ['L\'heure « 8:00 » doit être au format HH:MM, de 00:00 à 23:59.']];
        yield 'two invalid times' => [[$slot('abc', '25:00')], [
            'L\'heure « abc » doit être au format HH:MM, de 00:00 à 23:59.',
            'L\'heure « 25:00 » doit être au format HH:MM, de 00:00 à 23:59.',
        ]];
        yield 'start equals end' => [[$slot('08:00', '08:00')], ['Le créneau de 08:00 à 08:00 doit finir après son début.']];
        yield 'overnight slot' => [[$slot('22:00', '06:00')], [
            'Le créneau de 22:00 à 06:00 passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de 22:00 à 23:59 et de 00:00 à 06:00.',
        ]];
        yield 'slot ending at midnight' => [[$slot('22:00', '00:00')], [
            'Le créneau de 22:00 à 00:00 passe minuit, ce qui n\'est pas possible. Saisissez un créneau de 22:00 à 23:59.',
        ]];
        yield 'slot from the last minute to midnight' => [[$slot('23:59', '00:00')], [
            'Le créneau de 23:59 à 00:00 doit finir après son début.',
        ]];
        yield 'overnight slot starting at the last minute' => [[$slot('23:59', '06:00')], [
            'Le créneau de 23:59 à 06:00 passe minuit, ce qui n\'est pas possible. Saisissez un créneau de 00:00 à 06:00.',
        ]];
        yield 'slot ending after midnight' => [[$slot('22:00', '02:00')], [
            'Le créneau de 22:00 à 02:00 passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de 22:00 à 23:59 et de 00:00 à 02:00.',
        ]];
        yield 'overlapping slots' => [[$slot('08:00', '12:00'), $slot('11:00', '14:00')], [
            'Les créneaux de 08:00 à 12:00 et de 11:00 à 14:00 se chevauchent : les heures de début et de fin sont incluses dans un créneau.',
        ]];
        yield 'touching slots overlap because bounds are included' => [[$slot('08:00', '12:00'), $slot('12:00', '14:00')], [
            'Les créneaux de 08:00 à 12:00 et de 12:00 à 14:00 se chevauchent : les heures de début et de fin sont incluses dans un créneau.',
        ]];
        yield 'invalid slot is not compared for overlap' => [[$slot('08:00', '12:00'), $slot('22:00', '06:00')], [
            'Le créneau de 22:00 à 06:00 passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de 22:00 à 23:59 et de 00:00 à 06:00.',
        ]];
    }

    /**
     * @param list<string> $expectedMessages
     */
    #[DataProvider('pivotTimeSlotsProvider')]
    public function testTimeSlotsRequirementsApplyToRawPivotValues(mixed $pivotTimeSlots, array $expectedMessages): void
    {
        $this->assertSame($expectedMessages, $this->collectMessages($pivotTimeSlots, new TimeSlotsRequirements()));
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function frenchTimeSlotsProvider(): iterable
    {
        $slot = static fn (string $startTime, string $endTime): array => ['startTime' => $startTime, 'endTime' => $endTime];

        yield 'valid slots' => [[$slot('08:00', '12:00'), $slot('14:00', '18:30')], []];
        yield 'unreadable time' => [[$slot('abc', '12:00')], ["L'heure « abc » n'est pas lisible : saisissez une heure de 0h à 23h59, comme 8h ou 8h30."]];
        yield 'slot ending before its start' => [[$slot('22:00', '06:00')], [
            "Le créneau de 22h à 6h passe minuit, ce qui n'est pas possible. Saisissez deux créneaux : de 22h à 23h59 et de 0h à 6h.",
        ]];
        yield 'empty slot' => [[$slot('08:30', '08:30')], ['Le créneau de 8h30 à 8h30 doit finir après son début.']];
        yield 'slot ending at midnight' => [[$slot('18:00', '00:00')], [
            "Le créneau de 18h à 0h passe minuit, ce qui n'est pas possible. Saisissez un créneau de 18h à 23h59.",
        ]];
        yield 'slot starting at the last minute' => [[$slot('23:59', '06:00')], [
            "Le créneau de 23h59 à 6h passe minuit, ce qui n'est pas possible. Saisissez un créneau de 0h à 6h.",
        ]];
        yield 'overlapping slots' => [[$slot('08:00', '12:00'), $slot('11:30', '14:00')], [
            'Les créneaux de 8h à 12h et de 11h30 à 14h se chevauchent : les heures de début et de fin sont incluses dans un créneau.',
        ]];
    }

    /**
     * @param list<string> $expectedMessages
     */
    #[DataProvider('frenchTimeSlotsProvider')]
    public function testTimeSlotsRequirementsShowTheTimesInFrenchWhenAsked(mixed $pivotTimeSlots, array $expectedMessages): void
    {
        $this->assertSame($expectedMessages, $this->collectMessages($pivotTimeSlots, new TimeSlotsRequirements(showsTimesInFrench: true)));
    }

    public function testEveryAdvisedTimeSlotIsAccepted(): void
    {
        $times = ['00:00', '00:01', '06:00', '12:00', '23:58', '23:59'];
        $checkedAdviceCount = 0;

        foreach ($times as $startTime) {
            foreach ($times as $endTime) {
                $messages = $this->collectMessages([['startTime' => $startTime, 'endTime' => $endTime]], new TimeSlotsRequirements());

                foreach ($messages as $message) {
                    $adviceStartPosition = strpos($message, 'Saisissez');
                    if (false === $adviceStartPosition) {
                        continue;
                    }

                    $advice = substr($message, $adviceStartPosition);
                    preg_match_all('/de (\d{2}:\d{2}) à (\d{2}:\d{2})/', $advice, $advisedSlots, PREG_SET_ORDER);
                    $this->assertNotEmpty($advisedSlots, sprintf('The advice "%s" for %s to %s names no slot.', $advice, $startTime, $endTime));

                    foreach ($advisedSlots as [, $advisedStartTime, $advisedEndTime]) {
                        $this->assertSame(
                            [],
                            $this->collectMessages([['startTime' => $advisedStartTime, 'endTime' => $advisedEndTime]], new TimeSlotsRequirements()),
                            sprintf('The slot %s to %s advised for %s to %s is refused.', $advisedStartTime, $advisedEndTime, $startTime, $endTime),
                        );
                        ++$checkedAdviceCount;
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $checkedAdviceCount);
    }

    /**
     * @return list<string>
     */
    private function collectMessages(mixed $value, Constraint $constraint): array
    {
        $messages = [];
        foreach ($this->validator->validate($value, $constraint) as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }
}
