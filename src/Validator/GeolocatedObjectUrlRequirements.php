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
    public const string NOT_A_STRING_MESSAGE = "L'URL doit être une chaîne de caractères.";

    public const string NOT_AN_ABSOLUTE_URL_MESSAGE = 'Saisissez une adresse absolue commençant par http:// ou https://.';

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotBlank(message: "L'URL est obligatoire pour une source HTTP."),
                new Type(type: 'string', message: self::NOT_A_STRING_MESSAGE),
                new Url(
                    message: self::NOT_AN_ABSOLUTE_URL_MESSAGE,
                    protocols: ['http', 'https'],
                    requireTld: false,
                ),
            ]),
        ];
    }
}
