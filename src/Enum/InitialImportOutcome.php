<?php

declare(strict_types=1);

namespace App\Enum;

enum InitialImportOutcome: string
{
    case Imported = 'imported';
    case DatabaseAlreadyHoldsMaps = 'database_already_holds_maps';
    case NothingToImport = 'nothing_to_import';
    case InvalidConfiguration = 'invalid_configuration';
    case UnreadableConfiguration = 'unreadable_configuration';
}
