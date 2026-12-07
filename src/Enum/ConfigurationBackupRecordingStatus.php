<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationBackupRecordingStatus
{
    case Created;
    case IdenticalToNewest;
    case EmptyConfiguration;
    case UnreadableConfiguration;
    case Failed;
}
