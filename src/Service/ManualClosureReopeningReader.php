<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\FrenchDateFormat;
use App\Form\DataTransformer\FrenchTimeTransformer;
use App\Model\ManualClosureReopeningReading;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ManualClosureReopeningReader
{
    private const string NORMALIZED_TIME_PATTERN = '/^\d{2}:\d{2}$/';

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

        if ($isDateTyped) {
            $pivotDate = FrenchDateFormat::DayMonthAndYear->parseFrenchDate($typedDate);
            if (null === $pivotDate) {
                return ManualClosureReopeningReading::refused('Saisissez une date comme 15/12/2026.', ManualClosureReopeningReading::DATE_FIELD_NAME);
            }

            if (!$this->isExistingDate($pivotDate)) {
                return ManualClosureReopeningReading::refused(sprintf("Le %s n'existe pas.", $typedDate), ManualClosureReopeningReading::DATE_FIELD_NAME);
            }
        } else {
            $pivotDate = $now->format('Y-m-d');
        }

        $normalizedTime = $this->frenchTimeTransformer->reverseTransform($typedTime);
        if (null === $normalizedTime) {
            return ManualClosureReopeningReading::refused("Saisissez aussi l'heure de réouverture.", ManualClosureReopeningReading::TIME_FIELD_NAME);
        }

        if (1 !== preg_match(self::NORMALIZED_TIME_PATTERN, $normalizedTime)) {
            return ManualClosureReopeningReading::refused('Saisissez une heure comme 8h, 8h30 ou 08:30.', ManualClosureReopeningReading::TIME_FIELD_NAME);
        }

        $reopensAt = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i',
            $pivotDate . ' ' . $normalizedTime,
            new DateTimeZone(date_default_timezone_get()),
        );
        if (false === $reopensAt) {
            return ManualClosureReopeningReading::refused('Saisissez une heure comme 8h, 8h30 ou 08:30.', ManualClosureReopeningReading::TIME_FIELD_NAME);
        }

        if ($reopensAt <= $now) {
            $fieldToCorrect = $isDateTyped ? ManualClosureReopeningReading::DATE_FIELD_NAME : ManualClosureReopeningReading::TIME_FIELD_NAME;

            return ManualClosureReopeningReading::refused('Choisissez une réouverture à venir.', $fieldToCorrect);
        }

        return ManualClosureReopeningReading::reopeningAt($reopensAt);
    }

    private function isExistingDate(string $pivotDate): bool
    {
        [$year, $month, $day] = array_map('intval', explode('-', $pivotDate));

        return checkdate($month, $day, $year);
    }
}
