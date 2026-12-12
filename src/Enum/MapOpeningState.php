<?php

declare(strict_types=1);

namespace App\Enum;

enum MapOpeningState
{
    case OpenByTimeRules;
    case ClosedByTimeRules;
    case ClosedManually;

    public function getListLabel(): string
    {
        return match ($this) {
            self::OpenByTimeRules => 'Ouverte',
            self::ClosedByTimeRules => 'Fermée',
            self::ClosedManually => 'Fermée manuellement',
        };
    }

    public function getHeaderLabel(): string
    {
        return match ($this) {
            self::OpenByTimeRules => "Horaires\u{202F}: ouverte",
            self::ClosedByTimeRules => "Horaires\u{202F}: fermée",
            self::ClosedManually => 'Fermée manuellement',
        };
    }

    public function getScheduleStateCssClass(): string
    {
        return match ($this) {
            self::OpenByTimeRules => 'schedule-state-open',
            self::ClosedByTimeRules, self::ClosedManually => 'schedule-state-closed',
        };
    }

    public function isClosedManually(): bool
    {
        return match ($this) {
            self::ClosedManually => true,
            self::OpenByTimeRules, self::ClosedByTimeRules => false,
        };
    }
}
