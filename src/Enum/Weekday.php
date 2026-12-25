<?php

declare(strict_types=1);

namespace App\Enum;

enum Weekday: string
{
    case Monday = 'Monday';
    case Tuesday = 'Tuesday';
    case Wednesday = 'Wednesday';
    case Thursday = 'Thursday';
    case Friday = 'Friday';
    case Saturday = 'Saturday';
    case Sunday = 'Sunday';

    public function getFrenchLabel(): string
    {
        return match ($this) {
            self::Monday => 'Lundi',
            self::Tuesday => 'Mardi',
            self::Wednesday => 'Mercredi',
            self::Thursday => 'Jeudi',
            self::Friday => 'Vendredi',
            self::Saturday => 'Samedi',
            self::Sunday => 'Dimanche',
        };
    }

    public function getFrenchAbbreviation(): string
    {
        return match ($this) {
            self::Monday => 'lun.',
            self::Tuesday => 'mar.',
            self::Wednesday => 'mer.',
            self::Thursday => 'jeu.',
            self::Friday => 'ven.',
            self::Saturday => 'sam.',
            self::Sunday => 'dim.',
        };
    }
}
