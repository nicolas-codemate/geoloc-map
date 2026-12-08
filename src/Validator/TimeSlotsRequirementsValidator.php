<?php

declare(strict_types=1);

namespace App\Validator;

use App\Model\TimeSlot;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class TimeSlotsRequirementsValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof TimeSlotsRequirements) {
            throw new UnexpectedTypeException($constraint, TimeSlotsRequirements::class);
        }

        if (null === $value) {
            return;
        }

        if (!is_array($value)) {
            throw new UnexpectedValueException($value, 'array');
        }

        if ([] === $value) {
            $this->context->buildViolation($constraint->noTimeSlotMessage)->addViolation();

            return;
        }

        $acceptedTimeSlots = [];
        foreach ($value as $pivotTimeSlot) {
            $timeSlot = $this->buildValidTimeSlot($pivotTimeSlot, $constraint);
            if (null === $timeSlot) {
                continue;
            }

            $this->reportOverlaps($timeSlot, $acceptedTimeSlots, $constraint);
            $acceptedTimeSlots[] = $timeSlot;
        }
    }

    private function buildValidTimeSlot(mixed $pivotTimeSlot, TimeSlotsRequirements $constraint): ?TimeSlot
    {
        $startTime = is_array($pivotTimeSlot) ? ($pivotTimeSlot['startTime'] ?? null) : null;
        $endTime = is_array($pivotTimeSlot) ? ($pivotTimeSlot['endTime'] ?? null) : null;

        if (!is_string($startTime) || '' === $startTime || !is_string($endTime) || '' === $endTime) {
            $this->context->buildViolation($constraint->incompleteTimeSlotMessage)->addViolation();

            return null;
        }

        $bothTimesAreValid = true;
        foreach ([$startTime, $endTime] as $time) {
            if (TimeSlot::isValidTime($time)) {
                continue;
            }

            $this->context->buildViolation($constraint->invalidTimeMessage)
                ->setParameter('{{ value }}', $time)
                ->addViolation();
            $bothTimesAreValid = false;
        }

        if (!$bothTimesAreValid) {
            return null;
        }

        if ($startTime === $endTime || ('23:59' === $startTime && '00:00' === $endTime)) {
            $this->context->buildViolation($constraint->emptyTimeSlotMessage)
                ->setParameter('{{ start }}', $startTime)
                ->setParameter('{{ end }}', $endTime)
                ->addViolation();

            return null;
        }

        if ('00:00' === $endTime) {
            $this->context->buildViolation($constraint->slotEndingAtMidnightMessage)
                ->setParameter('{{ start }}', $startTime)
                ->addViolation();

            return null;
        }

        if ('23:59' === $startTime) {
            $this->context->buildViolation($constraint->overnightSlotStartingAtLastMinuteMessage)
                ->setParameter('{{ end }}', $endTime)
                ->addViolation();

            return null;
        }

        if ($startTime > $endTime) {
            $this->context->buildViolation($constraint->overnightTimeSlotMessage)
                ->setParameter('{{ start }}', $startTime)
                ->setParameter('{{ end }}', $endTime)
                ->addViolation();

            return null;
        }

        return new TimeSlot($startTime, $endTime);
    }

    /**
     * @param list<TimeSlot> $acceptedTimeSlots
     */
    private function reportOverlaps(TimeSlot $timeSlot, array $acceptedTimeSlots, TimeSlotsRequirements $constraint): void
    {
        foreach ($acceptedTimeSlots as $acceptedTimeSlot) {
            if (!$acceptedTimeSlot->overlaps($timeSlot)) {
                continue;
            }

            $this->context->buildViolation($constraint->overlappingTimeSlotsMessage)
                ->setParameter('{{ a }}', sprintf('%s à %s', $acceptedTimeSlot->startTime, $acceptedTimeSlot->endTime))
                ->setParameter('{{ b }}', sprintf('%s à %s', $timeSlot->startTime, $timeSlot->endTime))
                ->addViolation();
        }
    }
}
