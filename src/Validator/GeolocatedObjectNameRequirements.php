<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

/**
 * Applies to the name of one geolocated object, as stored and as written in GEOLOC_OBJECTS.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class GeolocatedObjectNameRequirements extends Compound
{
    public const int MAXIMUM_LENGTH = 255;

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotBlank(message: "Le nom de l'objet est obligatoire."),
                new Type(type: 'string', message: "Le nom de l'objet doit être une chaîne de caractères."),
                new Length(max: self::MAXIMUM_LENGTH, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.'),
            ]),
        ];
    }
}
