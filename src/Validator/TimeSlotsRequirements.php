<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Applies to the time slots of one time rule, as stored and as written in GEOLOC_OBJECTS:
 * a list of {startTime, endTime}, or null when the rule is open or closed all day.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class TimeSlotsRequirements extends Constraint
{
    public string $noTimeSlotMessage = 'Ajoutez au moins un créneau horaire.';

    public string $incompleteTimeSlotMessage = "Chaque créneau a besoin d'un début et d'une fin.";

    public string $invalidTimeMessage = "L'heure « {{ value }} » doit être au format HH:MM, de 00:00 à 23:59.";

    public string $emptyTimeSlotMessage = 'Le créneau de {{ start }} à {{ end }} doit finir après son début.';

    public string $invalidTimeInFrenchMessage = "L'heure « {{ value }} » n'est pas lisible : saisissez une heure de 0h à 23h59, comme 8h ou 8h30.";

    public string $overnightTimeSlotMessage = 'Le créneau de {{ start }} à {{ end }} passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de {{ start }} à {{ last_minute }} et de {{ midnight }} à {{ end }}.';

    public string $overnightSlotStartingAtLastMinuteMessage = 'Le créneau de {{ last_minute }} à {{ end }} passe minuit, ce qui n\'est pas possible. Saisissez un créneau de {{ midnight }} à {{ end }}.';

    public string $slotEndingAtMidnightMessage = 'Le créneau de {{ start }} à {{ midnight }} passe minuit, ce qui n\'est pas possible. Saisissez un créneau de {{ start }} à {{ last_minute }}.';

    public string $overlappingTimeSlotsMessage = 'Les créneaux de {{ a }} et de {{ b }} se chevauchent : les heures de début et de fin sont incluses dans un créneau.';

    /**
     * @param bool $showsTimesInFrench quotes the times as typed in the form (`8h30`), not in the pivot format (`08:30`)
     */
    public function __construct(public bool $showsTimesInFrench = false, ?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }
}
