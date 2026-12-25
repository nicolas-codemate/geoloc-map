<?php

declare(strict_types=1);

namespace App\Enum;

enum EncryptionKeySetupRequirement
{
    /**
     * A usable key comes from GEOLOC_ENCRYPTION_KEY or from the key file.
     */
    case NotNeeded;

    /**
     * No key, and nothing on the volume was encrypted with one.
     */
    case GenerateNew;

    /**
     * No key, but the base or the backups directory holds encrypted data: only the key it was encrypted with can read it.
     */
    case AskExisting;

    /**
     * No usable key, but a key file exists: it cannot be read, holds no valid key, or links to nothing.
     * The setup never replaces it, so it saves nothing until the file is fixed or removed.
     */
    case UnusableKeyFile;
}
