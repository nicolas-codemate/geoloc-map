<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\DatabaseConfigurationState;
use App\Security\AdministratorPasswordHash;

/**
 * Call it in database mode only, through a service closure. Nothing is cached: the key and the hash can be written while the workers run.
 */
final readonly class DatabaseConfigurationStateResolver
{
    public function __construct(
        private GeolocEncryptionKeyChecker $geolocEncryptionKeyChecker,
        private AdministratorPasswordHash $administratorPasswordHash,
    ) {
    }

    /**
     * A malformed key file or stored hash counts as missing: the start refuses them, a request does not.
     * A database error other than a missing base file, table or row propagates.
     */
    public function resolve(): DatabaseConfigurationState
    {
        $hasUsableEncryptionKey = $this->geolocEncryptionKeyChecker->hasUsableKey();
        $hasRecognizedPasswordHash = null !== $this->administratorPasswordHash->findRecognizedHash();

        if ($hasUsableEncryptionKey) {
            return $hasRecognizedPasswordHash ? DatabaseConfigurationState::Configured : DatabaseConfigurationState::PasswordHashMissing;
        }

        return $hasRecognizedPasswordHash ? DatabaseConfigurationState::EncryptionKeyMissing : DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing;
    }
}
