<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Strict: an import or a restoration reports what is invalid as errors, and any error refuses every map. Tolerant: json
 * mode replaces or drops what is invalid, with a warning. PivotMessages::$keptValueContext tells separately whether the
 * reading keeps the values json mode serves as they are.
 */
enum PivotReadingMode
{
    case Strict;
    case Tolerant;
}
