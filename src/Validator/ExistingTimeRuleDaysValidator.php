<?php

declare(strict_types=1);

namespace App\Validator;

use App\Enum\DayMatcherType;
use App\Enum\FrenchDateFormat;
use App\Exception\InvalidDayMatcherException;
use App\Model\DayMatcher;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class ExistingTimeRuleDaysValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ExistingTimeRuleDays) {
            throw new UnexpectedTypeException($constraint, ExistingTimeRuleDays::class);
        }

        if (null === $value) {
            return;
        }

        if (!is_array($value)) {
            throw new UnexpectedValueException($value, 'array');
        }

        foreach ($value as $pivotDay) {
            if (!is_string($pivotDay)) {
                $this->context->buildViolation($constraint->notAStringMessage)->addViolation();

                continue;
            }

            $this->validatePivotDay($pivotDay, $constraint);
        }
    }

    private function validatePivotDay(string $pivotDay, ExistingTimeRuleDays $constraint): void
    {
        try {
            $dayMatcher = DayMatcher::fromString($pivotDay);
        } catch (InvalidDayMatcherException) {
            $this->context->buildViolation($constraint->unknownDayMessage)
                ->setParameter('{{ value }}', $pivotDay)
                ->addViolation();

            return;
        }

        if ($dayMatcher->designatesAnExistingDate()) {
            return;
        }

        [$missingDateMessage, $frenchDateFormat] = match ($dayMatcher->getType()) {
            DayMatcherType::FixedMonthDay => [$constraint->missingFixedMonthDayMessage, FrenchDateFormat::DayAndMonth],
            DayMatcherType::FullDate => [$constraint->missingFullDateMessage, FrenchDateFormat::DayMonthAndYear],
            DayMatcherType::DayOfWeek, DayMatcherType::Holiday, DayMatcherType::AllFrenchHolidays => [$constraint->unknownDayMessage, null],
        };

        $quotedDay = $constraint->showsDatesInFrench && null !== $frenchDateFormat
            ? $frenchDateFormat->formatPivotDate($pivotDay)
            : $pivotDay;

        $this->context->buildViolation($missingDateMessage)
            ->setParameter('{{ value }}', $quotedDay)
            ->addViolation();
    }
}
