<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Type;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class MapNameRequirements extends Compound
{
    public const int MAXIMUM_LENGTH = 255;

    protected function getConstraints(array $options): array
    {
        return [
            new Sequentially([
                new NotBlank(message: 'Le nom de la carte est obligatoire.'),
                new Type(type: 'string', message: 'Le nom de la carte doit être une chaîne de caractères.'),
                new Length(max: self::MAXIMUM_LENGTH, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.'),
                new Regex(pattern: '/^[A-Za-z0-9_-]+\z/', message: 'Le nom ne peut contenir que des lettres, des chiffres, « _ » et « - ».'),
                new Regex(pattern: '/^(admin\z|_)/i', message: 'Ce nom est réservé : choisissez-en un autre.', match: false),
            ]),
        ];
    }
}
