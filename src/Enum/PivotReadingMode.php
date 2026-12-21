<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Strict: the import refuses every map on any error. Tolerant: json mode reads one map, replacing or dropping what is invalid.
 * StrictKeepingJsonModeValues: the restoration of a backup refuses what the import refuses, except the four values json
 * mode keeps as they are (a map name, a refresh interval, a last known position max age, an object URL), which are warnings.
 */
enum PivotReadingMode
{
    case Strict;
    case Tolerant;
    case StrictKeepingJsonModeValues;

    public function keepsTheValuesJsonModeKeeps(): bool
    {
        return match ($this) {
            self::Strict => false,
            self::Tolerant, self::StrictKeepingJsonModeValues => true,
        };
    }
}
