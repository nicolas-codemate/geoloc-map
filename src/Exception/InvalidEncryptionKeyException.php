<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\DocumentationSection;
use InvalidArgumentException;

class InvalidEncryptionKeyException extends InvalidArgumentException
{
    public static function missing(): self
    {
        return new self(sprintf(
            'GEOLOC_ENCRYPTION_KEY is empty. Database mode stores the API keys of the sources encrypted with this key. Generate one with "php bin/console app:encryption-key:generate", run without the container entrypoint (see %s), and set it in GEOLOC_ENCRYPTION_KEY.',
            DocumentationSection::EncryptionKey->pointer(),
        ));
    }

    public static function malformed(): self
    {
        return new self(sprintf(
            'GEOLOC_ENCRYPTION_KEY is not a valid key: 43 base64url characters encoding 32 bytes are expected. Generate one with "php bin/console app:encryption-key:generate", run without the container entrypoint (see %s).',
            DocumentationSection::EncryptionKey->pointer(),
        ));
    }
}
