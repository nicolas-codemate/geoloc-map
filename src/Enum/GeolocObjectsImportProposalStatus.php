<?php

declare(strict_types=1);

namespace App\Enum;

enum GeolocObjectsImportProposalStatus
{
    case BaseHoldsMaps;
    case NothingToImport;
    case Unreadable;
    case NoImportableMap;
    case Importable;
}
