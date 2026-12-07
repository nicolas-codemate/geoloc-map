<?php

declare(strict_types=1);

namespace App\Enum;

enum ConfigurationBackupRecordingStatus: string
{
    case Created = 'created';
    case IdenticalToNewest = 'identical-to-newest';
    case EmptyConfiguration = 'empty-configuration';
    case UnreadableConfiguration = 'unreadable-configuration';
    case Failed = 'failed';
}
