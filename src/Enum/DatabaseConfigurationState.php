<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Every state but Configured is the "not configured yet" state of the documentation: the container starts, and /admin answers 404.
 */
enum DatabaseConfigurationState
{
    case Configured;
    case PasswordHashMissing;
    case EncryptionKeyMissing;
    case EncryptionKeyAndPasswordHashMissing;

    public function hasEncryptionKey(): bool
    {
        return match ($this) {
            self::Configured, self::PasswordHashMissing => true,
            self::EncryptionKeyMissing, self::EncryptionKeyAndPasswordHashMissing => false,
        };
    }
}
