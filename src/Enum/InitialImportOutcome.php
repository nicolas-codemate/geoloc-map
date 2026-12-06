<?php

declare(strict_types=1);

namespace App\Enum;

enum InitialImportOutcome
{
    case Imported;
    case DatabaseAlreadyHoldsMaps;
    case NothingToImport;
    case InvalidConfiguration;
    case UnreadableConfiguration;
}
