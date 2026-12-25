<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

/**
 * Applies to the list of days of one time rule, as stored and as written in GEOLOC_OBJECTS.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class TimeRuleDaysRequirements extends Compound
{
    public const string NOT_A_LIST_MESSAGE = 'Les jours doivent être une liste.';

    public function __construct(public bool $showsDatesInFrench = false, ?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);
    }

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new Type(type: 'array', message: self::NOT_A_LIST_MESSAGE),
                new Count(min: 1, minMessage: 'Choisissez au moins un jour pour cette règle.'),
                new ExistingTimeRuleDays(showsDatesInFrench: $this->showsDatesInFrench),
            ]),
        ];
    }
}
