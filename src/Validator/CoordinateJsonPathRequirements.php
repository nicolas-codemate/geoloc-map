<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

/**
 * Applies to the latitude or longitude path of an object read through HTTP, as stored and as written in GEOLOC_OBJECTS.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class CoordinateJsonPathRequirements extends Compound
{
    public const int MAXIMUM_LENGTH = 255;

    public const string NOT_A_STRING_MESSAGE = 'Le chemin doit être une chaîne de caractères.';

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotBlank(message: 'Le chemin est obligatoire pour une source HTTP.'),
                new Type(type: 'string', message: self::NOT_A_STRING_MESSAGE),
                new Length(max: self::MAXIMUM_LENGTH, maxMessage: 'Le chemin ne peut pas dépasser {{ limit }} caractères.'),
            ]),
        ];
    }
}
