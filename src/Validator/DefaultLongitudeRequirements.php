<?php

declare(strict_types=1);

namespace App\Validator;

use App\Model\Coordinates;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class DefaultLongitudeRequirements extends Compound
{
    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotNull(message: 'La longitude est obligatoire.'),
                new Type(type: ['int', 'float'], message: 'La longitude doit être un nombre.'),
                new Range(notInRangeMessage: 'La longitude doit être comprise entre {{ min }} et {{ max }}.', min: Coordinates::MINIMUM_LONGITUDE, max: Coordinates::MAXIMUM_LONGITUDE),
            ]),
        ];
    }
}
