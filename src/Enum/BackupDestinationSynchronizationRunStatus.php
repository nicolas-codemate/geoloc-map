<?php

declare(strict_types=1);

namespace App\Enum;

enum BackupDestinationSynchronizationRunStatus
{
    case NoDestination;
    case InvalidConfiguration;
    case AlreadyRunning;
    case Failed;
    case Ran;
}
