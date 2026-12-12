<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\FrenchDateFormat;
use App\Form\DataTransformer\FrenchTimeTransformer;
use App\Model\DayMatcher;
use App\Model\ManualClosureReopeningReading;
use App\Model\TimeSlot;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final readonly class ManualClosureReopeningReader
{
    private const string WALL_CLOCK_TIME_FORMAT = 'Y-m-d H:i';

    public function __construct(
        private FrenchTimeTransformer $frenchTimeTransformer,
    ) {
    }

    public function read(string $typedDate, string $typedTime, DateTimeImmutable $now): ManualClosureReopeningReading
    {
        $typedDate = trim($typedDate);
        $typedTime = trim($typedTime);

        if ('' === $typedDate && '' === $typedTime) {
            return ManualClosureReopeningReading::untilManualReopening();
        }

        $isDateTyped = '' !== $typedDate;
        $defaultTimeZone = new DateTimeZone(date_default_timezone_get());

        if ($isDateTyped) {
            $pivotDate = FrenchDateFormat::DayMonthAndYear->parseFrenchDate($typedDate);
            if (null === $pivotDate) {
                return ManualClosureReopeningReading::refused('Saisissez une date comme 15/12/2026.', ManualClosureReopeningReading::DATE_FIELD_NAME);
            }

            if (!DayMatcher::fromString($pivotDate)->designatesAnExistingDate()) {
                return ManualClosureReopeningReading::refused(sprintf("Le %s n'existe pas.", $typedDate), ManualClosureReopeningReading::DATE_FIELD_NAME);
            }
        } else {
            $pivotDate = $now->setTimezone($defaultTimeZone)->format('Y-m-d');
        }

        $normalizedTime = $this->frenchTimeTransformer->reverseTransform($typedTime);
        if (null === $normalizedTime) {
            return ManualClosureReopeningReading::refused("Saisissez aussi l'heure de réouverture.", ManualClosureReopeningReading::TIME_FIELD_NAME);
        }

        if (!TimeSlot::isValidTime($normalizedTime)) {
            return ManualClosureReopeningReading::refused('Saisissez une heure comme 8h, 8h30 ou 08:30.', ManualClosureReopeningReading::TIME_FIELD_NAME);
        }

        $typedWallClockTime = $pivotDate . ' ' . $normalizedTime;
        $reopensAt = DateTimeImmutable::createFromFormat('!' . self::WALL_CLOCK_TIME_FORMAT, $typedWallClockTime, $defaultTimeZone)
            ?: throw new LogicException('A validated date and time always form a wall clock time.');

        if ($reopensAt->format(self::WALL_CLOCK_TIME_FORMAT) !== $typedWallClockTime) {
            return ManualClosureReopeningReading::refused(
                sprintf(
                    "L'heure %s n'existe pas le %s (changement d'heure).",
                    FrenchHourFormatter::formatPivotTime($normalizedTime),
                    FrenchDateFormat::DayMonthAndYear->formatPivotDate($pivotDate),
                ),
                ManualClosureReopeningReading::TIME_FIELD_NAME,
            );
        }

        if ($reopensAt <= $now) {
            $fieldToCorrect = $isDateTyped ? ManualClosureReopeningReading::DATE_FIELD_NAME : ManualClosureReopeningReading::TIME_FIELD_NAME;

            return ManualClosureReopeningReading::refused('Choisissez une réouverture à venir.', $fieldToCorrect);
        }

        return ManualClosureReopeningReading::reopeningAt($reopensAt);
    }
}
