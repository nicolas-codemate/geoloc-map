<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class ExistingTimeRuleDays extends Constraint
{
    public string $notAStringMessage = 'Chaque jour doit être une chaîne de caractères.';

    public string $unknownDayMessage = "« {{ value }} » n'est pas un jour reconnu.";

    public string $missingFixedMonthDayMessage = "La date annuelle « {{ value }} » n'existe pas.";

    public string $missingFullDateMessage = "La date « {{ value }} » n'existe pas.";

    /**
     * @param bool $showsDatesInFrench quotes a missing date as typed in the form (`30/02`), not in the pivot format (`02-30`)
     */
    public function __construct(public bool $showsDatesInFrench = false, ?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }
}
