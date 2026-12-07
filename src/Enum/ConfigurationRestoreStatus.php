<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationRestoreStatus
{
    case Restored;
    case RefusedByValidation;
    case RefusedUnreadableCurrentConfiguration;
    case BeforeRestoreBackupFailed;
    case ConfigurationChanged;
    case StorageFailed;
}
