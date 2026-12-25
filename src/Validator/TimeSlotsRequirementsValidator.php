<?php

declare(strict_types=1);

namespace App\Validator;

use App\Model\TimeSlot;
use App\Service\FrenchHourFormatter;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class TimeSlotsRequirementsValidator extends ConstraintValidator
{
    private const string MIDNIGHT = '00:00';

    private const string LAST_MINUTE = '23:59';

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

            $invalidTimeMessage = $constraint->showsTimesInFrench ? $constraint->invalidTimeInFrenchMessage : $constraint->invalidTimeMessage;
            $this->context->buildViolation($invalidTimeMessage)
                ->setParameter('{{ value }}', $time)
                ->addViolation();
            $bothTimesAreValid = false;
        }

        if (!$bothTimesAreValid) {
            return null;
        }

        $displayedStartTime = $this->formatTime($startTime, $constraint);
        $displayedEndTime = $this->formatTime($endTime, $constraint);
        $displayedMidnight = $this->formatTime(self::MIDNIGHT, $constraint);
        $displayedLastMinute = $this->formatTime(self::LAST_MINUTE, $constraint);

        if ($startTime === $endTime || (self::LAST_MINUTE === $startTime && self::MIDNIGHT === $endTime)) {
            $this->context->buildViolation($constraint->emptyTimeSlotMessage)
                ->setParameter('{{ start }}', $displayedStartTime)
                ->setParameter('{{ end }}', $displayedEndTime)
                ->addViolation();

            return null;
        }

        if (self::MIDNIGHT === $endTime) {
            $this->context->buildViolation($constraint->slotEndingAtMidnightMessage)
                ->setParameter('{{ start }}', $displayedStartTime)
                ->setParameter('{{ midnight }}', $displayedMidnight)
                ->setParameter('{{ last_minute }}', $displayedLastMinute)
                ->addViolation();

            return null;
        }

        if (self::LAST_MINUTE === $startTime) {
            $this->context->buildViolation($constraint->overnightSlotStartingAtLastMinuteMessage)
                ->setParameter('{{ end }}', $displayedEndTime)
                ->setParameter('{{ midnight }}', $displayedMidnight)
                ->setParameter('{{ last_minute }}', $displayedLastMinute)
                ->addViolation();

            return null;
        }

        if ($startTime > $endTime) {
            $this->context->buildViolation($constraint->overnightTimeSlotMessage)
                ->setParameter('{{ start }}', $displayedStartTime)
                ->setParameter('{{ end }}', $displayedEndTime)
                ->setParameter('{{ midnight }}', $displayedMidnight)
                ->setParameter('{{ last_minute }}', $displayedLastMinute)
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
                ->setParameter('{{ a }}', $this->describeTimeSlot($acceptedTimeSlot, $constraint))
                ->setParameter('{{ b }}', $this->describeTimeSlot($timeSlot, $constraint))
                ->addViolation();
        }
    }

    private function describeTimeSlot(TimeSlot $timeSlot, TimeSlotsRequirements $constraint): string
    {
        return sprintf('%s à %s', $this->formatTime($timeSlot->startTime, $constraint), $this->formatTime($timeSlot->endTime, $constraint));
    }

    private function formatTime(string $pivotTime, TimeSlotsRequirements $constraint): string
    {
        return $constraint->showsTimesInFrench ? FrenchHourFormatter::formatPivotTime($pivotTime) : $pivotTime;
    }
}
