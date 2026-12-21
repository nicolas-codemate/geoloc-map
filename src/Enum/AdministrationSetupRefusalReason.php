<?php

declare(strict_types=1);

namespace App\Enum;

enum AdministrationSetupRefusalReason
{
    /**
     * The key or the password hash was stored since the page was shown, from another browser or by hand.
     */
    case RequirementsChanged;

    case AnotherSetupInProgress;

    case InvalidEncryptionKey;

    case EncryptionKeyDoesNotDecryptStoredData;

    case NothingWritten;

    case UnusableEncryptionKeyFile;

    /**
     * The key file was written, the password hash was not: the next attempt asks the password only.
     */
    case OnlyEncryptionKeyWritten;
}
