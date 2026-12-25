<?php

declare(strict_types=1);

namespace App\Service;

final readonly class GeolocEncryptionKeyGenerator
{
    /**
     * Returns a new key in the format GEOLOC_ENCRYPTION_KEY and the key file expect: 43 base64url characters encoding 32 bytes.
     */
    public function generateEncodedKey(): string
    {
        $decodedEncryptionKey = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        $encodedEncryptionKey = sodium_bin2base64($decodedEncryptionKey, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        sodium_memzero($decodedEncryptionKey);

        return $encodedEncryptionKey;
    }
}
