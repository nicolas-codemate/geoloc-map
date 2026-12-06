<?php

declare(strict_types=1);

namespace App\Enum;

enum TimeRuleMode: string
{
    case TimeSlots = 'time_slots';
    case OpenAllDay = 'open_all_day';
    case ClosedAllDay = 'closed_all_day';

    public function getFrenchLabel(): string
    {
        return match ($this) {
            self::TimeSlots => 'Créneaux horaires',
            self::OpenAllDay => 'Ouvert toute la journée',
            self::ClosedAllDay => 'Fermé toute la journée',
        };
    }
}
