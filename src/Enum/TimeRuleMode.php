<?php

declare(strict_types=1);

namespace App\Enum;

use App\Model\TimeRule;

enum TimeRuleMode: string
{
    case TimeSlots = 'time_slots';
    case OpenAllDay = 'open_all_day';
    case ClosedAllDay = 'closed_all_day';

    public static function fromPivotStartTime(string $startTime): self
    {
        return match ($startTime) {
            TimeRule::OPEN_KEYWORD => self::OpenAllDay,
            TimeRule::CLOSED_KEYWORD => self::ClosedAllDay,
            default => self::TimeSlots,
        };
    }

    public function getFrenchLabel(): string
    {
        return match ($this) {
            self::TimeSlots => 'Créneaux horaires',
            self::OpenAllDay => 'Ouvert toute la journée',
            self::ClosedAllDay => 'Fermé toute la journée',
        };
    }
}
