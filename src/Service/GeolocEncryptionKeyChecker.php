<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationStorageMode;
use App\Enum\EncryptionKeyOrigin;
use App\Exception\InvalidEncryptionKeyException;
use App\Model\GeolocEncryptionKey;
use SensitiveParameter;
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
        $geolocEncryptionKey = $this->geolocEncryptionKeySource->find() ?? throw $this->createMissingKeyException();

        $this->assertEncodedKeyIsValid($geolocEncryptionKey);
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
        return null !== $this->findUsableKeyOrigin();
    }

    /**
     * Null when there is no usable key: missing, malformed or unreadable.
     */
    public function findUsableKeyOrigin(): ?EncryptionKeyOrigin
    {
        try {
            $geolocEncryptionKey = $this->geolocEncryptionKeySource->find();
            if (null === $geolocEncryptionKey) {
                return null;
            }

            $this->assertEncodedKeyIsValid($geolocEncryptionKey);
        } catch (InvalidEncryptionKeyException) {
            return null;
        }

        return $geolocEncryptionKey->origin;
    }

    /**
     * Checks a key that is neither the variable nor the key file, such as a key typed by the administrator.
     * Returns its 32 bytes, or null when it is not a usable key.
     */
    public function decodeGivenKey(#[SensitiveParameter] string $encodedKey): ?string
    {
        try {
            $decodedEncryptionKey = sodium_base642bin($encodedKey, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            return null;
        }

        if (SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES !== strlen($decodedEncryptionKey)) {
            sodium_memzero($decodedEncryptionKey);

            return null;
        }

        return $decodedEncryptionKey;
    }

    private function assertEncodedKeyIsValid(GeolocEncryptionKey $geolocEncryptionKey): void
    {
        $decodedEncryptionKey = $this->decodeKey($geolocEncryptionKey);
        sodium_memzero($decodedEncryptionKey);
    }

    private function decodeKey(GeolocEncryptionKey $geolocEncryptionKey): string
    {
        return $this->decodeGivenKey($geolocEncryptionKey->encodedKey) ?? throw $this->createMalformedKeyException($geolocEncryptionKey->origin);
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
