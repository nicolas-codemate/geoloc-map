<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\InvalidEncryptionKeyException;
use Symfony\Component\KeyManagement\Exception\KeyNotFoundException;
use Symfony\Component\KeyManagement\Exception\RuntimeException as KeyManagementRuntimeException;
use Symfony\Component\KeyManagement\KeyLoader\KeyLoaderInterface;

/**
 * Reads the key at each encryption and decryption, so a key file written while the workers run is used without a restart.
 */
final readonly class GeolocEncryptionKeyLoader implements KeyLoaderInterface
{
    public function __construct(
        private GeolocEncryptionKeyChecker $geolocEncryptionKeyChecker,
    ) {
    }

    public function load(string $keyId): string
    {
        if (ContentEncrypter::KEY_IDENTIFIER !== $keyId) {
            throw new KeyNotFoundException($keyId);
        }

        try {
            return $this->geolocEncryptionKeyChecker->decodeUsableKey();
        } catch (InvalidEncryptionKeyException $invalidEncryptionKeyException) {
            throw new KeyManagementRuntimeException($invalidEncryptionKeyException->getMessage(), 0, $invalidEncryptionKeyException);
        }
    }
}
