<?php

declare(strict_types=1);

namespace App\Enum;

enum InitialImportStatus
{
    case Imported;
    case DatabaseAlreadyHoldsMaps;
    case NothingToImport;
    case InvalidConfiguration;
    case UnreadableConfiguration;
}
