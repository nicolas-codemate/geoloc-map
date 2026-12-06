<?php

declare(strict_types=1);

namespace App\Validator;

use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class UniqueGeolocatedObjectNameValidator extends ConstraintValidator
{
    public function __construct(private readonly MapDefinitionRepository $mapDefinitionRepository)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UniqueGeolocatedObjectName) {
            throw new UnexpectedTypeException($constraint, UniqueGeolocatedObjectName::class);
        }

        if (!$value instanceof GeolocatedObjectSettings) {
            throw new UnexpectedValueException($value, GeolocatedObjectSettings::class);
        }

        $geolocatedObjectName = $value->name;
        if (null === $value->mapDefinitionId || null === $geolocatedObjectName || '' === trim($geolocatedObjectName)) {
            return;
        }

        $nameIsAlreadyTaken = $this->mapDefinitionRepository->existsGeolocatedObjectNamedInMapIgnoringCase(
            $value->mapDefinitionId,
            $geolocatedObjectName,
            $value->geolocatedObjectId,
        );
        if (!$nameIsAlreadyTaken) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->atPath('name')
            ->addViolation();
    }
}
