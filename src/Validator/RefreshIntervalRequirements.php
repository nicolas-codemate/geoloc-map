<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\DivisibleBy;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

/**
 * Applies to the interval in milliseconds, as stored and as written in GEOLOC_OBJECTS.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class RefreshIntervalRequirements extends Compound
{
    public const int MINIMUM_IN_MILLISECONDS = 1000;

    public const int MAXIMUM_IN_MILLISECONDS = 86_400_000;

    public const int MILLISECONDS_PER_SECOND = 1000;

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotNull(message: "L'intervalle de rafraîchissement est obligatoire."),
                new Type(type: 'int', message: "L'intervalle de rafraîchissement doit être un nombre entier de secondes."),
                new Range(
                    notInRangeMessage: "L'intervalle de rafraîchissement doit être compris entre 1 et 86400 secondes.",
                    min: self::MINIMUM_IN_MILLISECONDS,
                    max: self::MAXIMUM_IN_MILLISECONDS,
                ),
                new DivisibleBy(value: self::MILLISECONDS_PER_SECOND, message: "L'intervalle de rafraîchissement doit être un nombre entier de secondes."),
            ]),
        ];
    }
}
