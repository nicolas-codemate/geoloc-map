<?php

declare(strict_types=1);

namespace App\Validator;

use App\Form\Model\MapSettings;
use App\Repository\MapDefinitionRepository;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class UniqueMapNameValidator extends ConstraintValidator
{
    public function __construct(private readonly MapDefinitionRepository $mapDefinitionRepository)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UniqueMapName) {
            throw new UnexpectedTypeException($constraint, UniqueMapName::class);
        }

        if (!$value instanceof MapSettings) {
            throw new UnexpectedValueException($value, MapSettings::class);
        }

        $mapName = $value->name;
        if (null === $mapName || '' === trim($mapName)) {
            return;
        }

        if (!$this->mapDefinitionRepository->existsMapNamedIgnoringCase($mapName, $value->mapDefinitionId)) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->atPath('name')
            ->addViolation();
    }
}
