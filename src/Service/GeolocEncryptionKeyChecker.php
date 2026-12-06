<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\InvalidEncryptionKeyException;
use SensitiveParameter;
use SodiumException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Inject it through a service closure: GEOLOC_ENCRYPTION_KEY is then resolved, and checked, in database mode only.
 */
final readonly class GeolocEncryptionKeyChecker
{
    public function __construct(
        #[Autowire(env: 'GEOLOC_ENCRYPTION_KEY')]
        #[SensitiveParameter]
        private string $encodedEncryptionKey,
    ) {
    }

    public function assertKeyIsValid(): void
    {
        if ('' === trim($this->encodedEncryptionKey)) {
            throw InvalidEncryptionKeyException::missing();
        }

        try {
            $decodedEncryptionKey = sodium_base642bin($this->encodedEncryptionKey, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            throw InvalidEncryptionKeyException::malformed();
        }

        $decodedKeyHasExpectedLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES === strlen($decodedEncryptionKey);
        sodium_memzero($decodedEncryptionKey);

        if (!$decodedKeyHasExpectedLength) {
            throw InvalidEncryptionKeyException::malformed();
        }
    }
}
