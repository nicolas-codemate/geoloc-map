<?php

declare(strict_types=1);

namespace App\Enum;

use App\Model\PivotMessages;

/**
 * Where a tolerant reading keeps a value the import refuses, which decides what its warning tells the reader to do.
 */
enum PivotKeptValueContext
{
    case JsonModeLog;
    case GeolocObjectsImport;
    case DatabaseRead;

    public function describeConsequenceOfAKeptValue(): string
    {
        return match ($this) {
            self::JsonModeLog => PivotMessages::VALUE_KEPT_IN_JSON_MODE_MESSAGE,
            self::GeolocObjectsImport => PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
            self::DatabaseRead => PivotMessages::VALUE_KEPT_AS_STORED_MESSAGE,
        };
    }
}
