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

    public string $overnightTimeSlotMessage = 'Le créneau de {{ start }} à {{ end }} passe minuit, ce qui n\'est pas possible. Saisissez deux créneaux : de {{ start }} à 23:59 et de 00:00 à {{ end }}.';

    public string $overnightSlotStartingAtLastMinuteMessage = 'Le créneau de 23:59 à {{ end }} passe minuit, ce qui n\'est pas possible. Saisissez un créneau de 00:00 à {{ end }}.';

    public string $slotEndingAtMidnightMessage = 'Le créneau de {{ start }} à 00:00 passe minuit, ce qui n\'est pas possible. Saisissez un créneau de {{ start }} à 23:59.';

    public string $overlappingTimeSlotsMessage = 'Les créneaux de {{ a }} et de {{ b }} se chevauchent : les heures de début et de fin sont incluses dans un créneau.';

    public function __construct(?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }
}
