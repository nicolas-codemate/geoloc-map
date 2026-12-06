<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\Constraints\Url;

/**
 * Applies to the URL of an object read through HTTP, as stored and as written in GEOLOC_OBJECTS.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class GeolocatedObjectUrlRequirements extends Compound
{
    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotBlank(message: "L'URL est obligatoire pour une source HTTP."),
                new Type(type: 'string', message: "L'URL doit être une chaîne de caractères."),
                new Url(
                    message: 'Saisissez une adresse absolue commençant par http:// ou https://.',
                    protocols: ['http', 'https'],
                    requireTld: false,
                ),
            ]),
        ];
    }
}
