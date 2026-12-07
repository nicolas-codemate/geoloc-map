<?php

declare(strict_types=1);

namespace App\Exception;

use InvalidArgumentException;

class InvalidEncryptionKeyException extends InvalidArgumentException
{
    public static function missing(): self
    {
        return new self('GEOLOC_ENCRYPTION_KEY is empty. Database mode stores the API keys of the sources encrypted with this key. Generate one with "php bin/console app:encryption-key:generate", run without the container entrypoint (see docs/administration.md, section "Encryption key"), and set it in GEOLOC_ENCRYPTION_KEY.');
    }

    public static function malformed(): self
    {
        return new self('GEOLOC_ENCRYPTION_KEY is not a valid key: 43 base64url characters encoding 32 bytes are expected. Generate one with "php bin/console app:encryption-key:generate", run without the container entrypoint (see docs/administration.md, section "Encryption key").');
    }
}
