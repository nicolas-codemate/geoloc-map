<?php

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class UniqueGeolocatedObjectName extends Constraint
{
    public string $message = 'Un objet de cette carte porte déjà ce nom.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
