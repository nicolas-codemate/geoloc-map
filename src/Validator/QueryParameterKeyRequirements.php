<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Charset;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

/**
 * Applies to the key of one query parameter, as stored and as written in GEOLOC_OBJECTS.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class QueryParameterKeyRequirements extends Compound
{
    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotBlank(message: 'La clé du paramètre est obligatoire.'),
                new Type(type: 'string', message: 'La clé du paramètre doit être une chaîne de caractères.'),
                new Charset(encodings: 'UTF-8', message: "La clé du paramètre contient des caractères qui ne sont pas en UTF-8\u{202F}: saisissez-la de nouveau."),
            ]),
        ];
    }
}
