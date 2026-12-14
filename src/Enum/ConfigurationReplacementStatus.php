<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationReplacementStatus
{
    case Replaced;
    case RefusedByValidation;
    case RefusedUnreadableCurrentConfiguration;
    case BeforeReplacementBackupFailed;
    case ConfigurationChanged;
    case StorageFailed;
}
