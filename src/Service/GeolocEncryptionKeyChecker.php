<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationStorageMode;
use App\Enum\EncryptionKeyOrigin;
use App\Exception\InvalidEncryptionKeyException;
use App\Model\GeolocEncryptionKey;
use SodiumException;

final readonly class GeolocEncryptionKeyChecker
{
    public function __construct(
        private GeolocEncryptionKeySource $geolocEncryptionKeySource,
        private ConfiguredStorageMode $configuredStorageMode,
    ) {
    }

    /**
     * @throws InvalidEncryptionKeyException
     */
    public function assertIsAbsentOrValid(): void
    {
        $geolocEncryptionKey = $this->geolocEncryptionKeySource->find();

        if (null === $geolocEncryptionKey) {
            return;
        }

        $this->assertEncodedKeyIsValid($geolocEncryptionKey);
    }

    /**
     * @throws InvalidEncryptionKeyException
     */
    public function assertKeyIsValid(): void
    {
        $decodedEncryptionKey = $this->decodeUsableKey();
        sodium_memzero($decodedEncryptionKey);
    }

    /**
     * Returns the 32 bytes of the key.
     *
     * @throws InvalidEncryptionKeyException
     */
    public function decodeUsableKey(): string
    {
        $geolocEncryptionKey = $this->geolocEncryptionKeySource->find() ?? throw $this->createMissingKeyException();

        return $this->decodeKey($geolocEncryptionKey);
    }

    public function hasUsableKey(): bool
    {
        try {
            $this->assertKeyIsValid();
        } catch (InvalidEncryptionKeyException) {
            return false;
        }

        return true;
    }

    private function assertEncodedKeyIsValid(GeolocEncryptionKey $geolocEncryptionKey): void
    {
        $decodedEncryptionKey = $this->decodeKey($geolocEncryptionKey);
        sodium_memzero($decodedEncryptionKey);
    }

    private function decodeKey(GeolocEncryptionKey $geolocEncryptionKey): string
    {
        try {
            $decodedEncryptionKey = sodium_base642bin($geolocEncryptionKey->encodedKey, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            throw $this->createMalformedKeyException($geolocEncryptionKey->origin);
        }

        if (SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES !== strlen($decodedEncryptionKey)) {
            sodium_memzero($decodedEncryptionKey);

            throw $this->createMalformedKeyException($geolocEncryptionKey->origin);
        }

        return $decodedEncryptionKey;
    }

    private function createMissingKeyException(): InvalidEncryptionKeyException
    {
        return match ($this->configuredStorageMode->resolve()) {
            ConfigurationStorageMode::Json => InvalidEncryptionKeyException::missing(),
            ConfigurationStorageMode::Database => InvalidEncryptionKeyException::missingFromVariableAndFile($this->geolocEncryptionKeySource->keyFilePath()),
        };
    }

    private function createMalformedKeyException(EncryptionKeyOrigin $encryptionKeyOrigin): InvalidEncryptionKeyException
    {
        return match ($encryptionKeyOrigin) {
            EncryptionKeyOrigin::EnvironmentVariable => InvalidEncryptionKeyException::malformed(),
            EncryptionKeyOrigin::DataDirectoryFile => InvalidEncryptionKeyException::malformedFile($this->geolocEncryptionKeySource->keyFilePath()),
        };
    }
}
