<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\FrenchDateFormat;
use App\Form\DataTransformer\FrenchTimeTransformer;
use App\Model\DayMatcher;
use App\Model\ManualClosureReopeningResult;
use App\Model\TimeSlot;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ManualClosureReopeningReader
{
    public function __construct(
        private FrenchTimeTransformer $frenchTimeTransformer,
    ) {
    }

    public function read(string $typedDate, string $typedTime, DateTimeImmutable $now): ManualClosureReopeningResult
    {
        $typedDate = trim($typedDate);
        $typedTime = trim($typedTime);

        if ('' === $typedDate && '' === $typedTime) {
            return ManualClosureReopeningResult::untilManualReopening();
        }

        $isDateTyped = '' !== $typedDate;
        $defaultTimeZone = new DateTimeZone(date_default_timezone_get());

        if ($isDateTyped) {
            $pivotDate = FrenchDateFormat::DayMonthAndYear->parseFrenchDate($typedDate);
            if (null === $pivotDate) {
                return ManualClosureReopeningResult::refused('Saisissez une date comme 15/12/2026.', ManualClosureReopeningResult::DATE_FIELD_NAME);
            }

            if (!DayMatcher::fromString($pivotDate)->designatesAnExistingDate()) {
                return ManualClosureReopeningResult::refused(sprintf("Le %s n'existe pas.", $typedDate), ManualClosureReopeningResult::DATE_FIELD_NAME);
            }
        } else {
            $pivotDate = $now->setTimezone($defaultTimeZone)->format('Y-m-d');
        }

        $normalizedTime = $this->frenchTimeTransformer->reverseTransform($typedTime);
        if (null === $normalizedTime) {
            return ManualClosureReopeningResult::refused("Saisissez aussi l'heure de réouverture.", ManualClosureReopeningResult::TIME_FIELD_NAME);
        }

        if (!TimeSlot::isValidTime($normalizedTime)) {
            return ManualClosureReopeningResult::refused('Saisissez une heure comme 8h, 8h30 ou 08:30.', ManualClosureReopeningResult::TIME_FIELD_NAME);
        }

        $instantsOfTheWallClockTime = WallClockTimeResolver::findInstantsInZone($pivotDate, $normalizedTime, $defaultTimeZone);

        if ([] === $instantsOfTheWallClockTime) {
            return ManualClosureReopeningResult::refused(
                sprintf(
                    "L'heure %s n'existe pas le %s (changement d'heure).",
                    FrenchHourFormatter::formatPivotTime($normalizedTime),
                    FrenchDateFormat::DayMonthAndYear->formatPivotDate($pivotDate),
                ),
                ManualClosureReopeningResult::TIME_FIELD_NAME,
            );
        }

        $reopensAt = $this->findFirstInstantAfterNow($instantsOfTheWallClockTime, $now);

        if (null === $reopensAt) {
            $fieldToCorrect = $isDateTyped ? ManualClosureReopeningResult::DATE_FIELD_NAME : ManualClosureReopeningResult::TIME_FIELD_NAME;

            return ManualClosureReopeningResult::refused('Choisissez une réouverture à venir.', $fieldToCorrect);
        }

        return ManualClosureReopeningResult::reopeningAt($reopensAt);
    }

    /**
     * Like a time rule, a repeated time designates its first pass, unless that pass is already over: during the
     * repeated hour, 2h30 still designates the second pass to come.
     *
     * @param list<DateTimeImmutable> $instantsOfTheWallClockTime sorted from the earliest
     */
    private function findFirstInstantAfterNow(array $instantsOfTheWallClockTime, DateTimeImmutable $now): ?DateTimeImmutable
    {
        foreach ($instantsOfTheWallClockTime as $instantOfTheWallClockTime) {
            if ($instantOfTheWallClockTime > $now) {
                return $instantOfTheWallClockTime;
            }
        }

        return null;
    }
}
