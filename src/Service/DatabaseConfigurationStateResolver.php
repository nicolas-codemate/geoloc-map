<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\DatabaseConfigurationState;
use App\Enum\EncryptionKeyOrigin;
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
        $usableEncryptionKeyOrigin = $this->geolocEncryptionKeyChecker->findUsableKeyOrigin();
        $hasRecognizedPasswordHash = null !== $this->administratorPasswordHash->findRecognizedHash();

        if ($hasRecognizedPasswordHash) {
            return null === $usableEncryptionKeyOrigin ? DatabaseConfigurationState::EncryptionKeyMissing : DatabaseConfigurationState::Configured;
        }

        return match ($usableEncryptionKeyOrigin) {
            null => DatabaseConfigurationState::EncryptionKeyAndPasswordHashMissing,
            EncryptionKeyOrigin::EnvironmentVariable => DatabaseConfigurationState::PasswordHashMissingWithKeyVariable,
            EncryptionKeyOrigin::DataDirectoryFile => DatabaseConfigurationState::PasswordHashMissingWithKeyFile,
        };
    }
}
