<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class CustomMessageRequirements extends Compound
{
    public const int MAXIMUM_LENGTH = 500;

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new Type(type: 'string', message: 'Le message doit être une chaîne de caractères.'),
                new Length(max: self::MAXIMUM_LENGTH, maxMessage: 'Le message ne peut pas dépasser {{ limit }} caractères.'),
            ]),
        ];
    }
}
