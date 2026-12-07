<?php

declare(strict_types=1);

namespace App\Enum;

enum BackupDestinationSynchronizationOutcomeStatus
{
    case Succeeded;
    case Failed;
    case StoppedByTimeBudget;
    case MissedBackupRecordedDuringRun;
}
