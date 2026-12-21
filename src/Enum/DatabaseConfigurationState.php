<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Every state but Configured is the "not configured yet" state of the documentation: the container starts, and every /admin path
 * answers 404 except the setup page, opened by the address printed at start.
 */
enum DatabaseConfigurationState
{
    case Configured;
    case PasswordHashMissing;
    case EncryptionKeyMissing;
    case EncryptionKeyAndPasswordHashMissing;
}
