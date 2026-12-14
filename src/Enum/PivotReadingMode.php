<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Strict: the import refuses every map on any error. Tolerant: json mode reads one map, replacing or dropping what is invalid.
 */
enum PivotReadingMode
{
    case Strict;
    case Tolerant;
}
