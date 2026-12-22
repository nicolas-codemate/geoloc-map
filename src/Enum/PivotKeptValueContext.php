<?php

declare(strict_types=1);

namespace App\Enum;

use App\Model\PivotMessages;

/**
 * Where a reading keeps the four values json mode serves as they are although the import refuses them (a map name, a
 * refresh interval, a last known position max age, an object URL), which decides what their warning tells the reader to do.
 */
enum PivotKeptValueContext
{
    case JsonModeLog;
    case GeolocObjectsImport;
    case DatabaseRead;
    case BackupRestore;

    public function describeConsequenceOfAKeptValue(): string
    {
        return match ($this) {
            self::JsonModeLog => PivotMessages::VALUE_KEPT_IN_JSON_MODE_MESSAGE,
            self::GeolocObjectsImport => PivotMessages::VALUE_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE,
            self::DatabaseRead => PivotMessages::VALUE_KEPT_AS_STORED_MESSAGE,
            self::BackupRestore => PivotMessages::VALUE_RESTORED_AS_STORED_MESSAGE,
        };
    }

    public function describeConsequenceOfAKeptMapName(string $mapName): string
    {
        return match ($this) {
            self::JsonModeLog, self::DatabaseRead => $this->describeConsequenceOfAKeptValue(),
            self::GeolocObjectsImport => sprintf(PivotMessages::MAP_NAME_IMPORTED_AS_SERVED_IN_JSON_MODE_MESSAGE, $mapName),
            self::BackupRestore => sprintf(PivotMessages::MAP_NAME_RESTORED_AS_STORED_MESSAGE, $mapName),
        };
    }
}
