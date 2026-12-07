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
 * Applies to the duration in seconds, as stored and as written in GEOLOC_OBJECTS.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class LastKnownPositionMaxAgeRequirements extends Compound
{
    public const int MINIMUM_IN_SECONDS = 0;

    public const int MAXIMUM_IN_SECONDS = 604_800;

    public const int SECONDS_PER_MINUTE = 60;

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotNull(message: "La durée d'affichage de la dernière position connue est obligatoire."),
                new Type(type: 'int', message: "La durée d'affichage de la dernière position connue doit être un nombre entier de minutes."),
                new Range(
                    notInRangeMessage: "La durée d'affichage de la dernière position connue doit être comprise entre 0 et 10080 minutes.",
                    min: self::MINIMUM_IN_SECONDS,
                    max: self::MAXIMUM_IN_SECONDS,
                ),
                new DivisibleBy(value: self::SECONDS_PER_MINUTE, message: "La durée d'affichage de la dernière position connue doit être un nombre entier de minutes."),
            ]),
        ];
    }
}
