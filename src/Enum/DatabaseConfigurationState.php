<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Every state but Configured is the "not configured yet" state of the documentation: the container starts, and every /admin path
 * answers 404. The setup page, opened by the address printed at start, is the one exception in every state but
 * PasswordHashMissingWithKeyVariable, which prints no address.
 */
enum DatabaseConfigurationState
{
    case Configured;

    /**
     * A key in GEOLOC_ENCRYPTION_KEY without a hash is the documented way to run without administration: no setup page opens.
     */
    case PasswordHashMissingWithKeyVariable;

    /**
     * A key file without a hash is a setup interrupted between the key and the hash: the setup page asks the password.
     */
    case PasswordHashMissingWithKeyFile;

    case EncryptionKeyMissing;
    case EncryptionKeyAndPasswordHashMissing;
}
