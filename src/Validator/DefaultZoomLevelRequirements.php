<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class DefaultZoomLevelRequirements extends Compound
{
    public const int MINIMUM = 0;

    public const int MAXIMUM = 19;

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotNull(message: 'Le niveau de zoom est obligatoire.'),
                new Type(type: 'int', message: 'Le niveau de zoom doit être un nombre entier.'),
                new Range(notInRangeMessage: 'Le niveau de zoom doit être compris entre {{ min }} et {{ max }}.', min: self::MINIMUM, max: self::MAXIMUM),
            ]),
        ];
    }
}
