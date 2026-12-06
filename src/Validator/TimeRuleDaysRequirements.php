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
    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new Type(type: 'array'),
                new Count(min: 1, minMessage: 'Choisissez au moins un jour pour cette règle.'),
                new ExistingTimeRuleDays(),
            ]),
        ];
    }
}
