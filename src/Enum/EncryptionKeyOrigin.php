<?php

declare(strict_types=1);

namespace App\Enum;

enum EncryptionKeyOrigin
{
    case EnvironmentVariable;
    case DataDirectoryFile;
}
