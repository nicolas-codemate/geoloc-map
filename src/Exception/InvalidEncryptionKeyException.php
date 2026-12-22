<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\DocumentationSection;
use InvalidArgumentException;

class InvalidEncryptionKeyException extends InvalidArgumentException implements ConfigurationErrorInterface
{
    public static function missing(): self
    {
        return new self(sprintf(
            'GEOLOC_ENCRYPTION_KEY is empty. Database mode stores the API keys of the sources encrypted with this key. Generate one with "php bin/console app:encryption:generate-key", run without the container entrypoint (see %s), and set it in GEOLOC_ENCRYPTION_KEY.',
            DocumentationSection::EncryptionKey->pointer(),
        ));
    }

    public static function missingFromVariableAndFile(string $keyFilePath): self
    {
        return new self(sprintf(
            'GEOLOC_ENCRYPTION_KEY is empty. The key file "%s" does not exist either. Database mode stores the API keys of the sources encrypted with this key. Generate one with "php bin/console app:encryption:generate-key", run without the container entrypoint (see %s), and set it in GEOLOC_ENCRYPTION_KEY or write it to "%s".',
            $keyFilePath,
            DocumentationSection::EncryptionKey->pointer(),
            $keyFilePath,
        ));
    }

    public static function malformed(): self
    {
        return new self(sprintf(
            'GEOLOC_ENCRYPTION_KEY is not a valid key: 43 base64url characters encoding 32 bytes are expected. Generate one with "php bin/console app:encryption:generate-key", run without the container entrypoint (see %s).',
            DocumentationSection::EncryptionKey->pointer(),
        ));
    }

    public static function malformedFile(string $keyFilePath): self
    {
        return new self(sprintf(
            'The key file "%s" does not hold a valid key: 43 base64url characters encoding 32 bytes are expected, followed by at most one line break. Generate one with "php bin/console app:encryption:generate-key", run without the container entrypoint (see %s).',
            $keyFilePath,
            DocumentationSection::EncryptionKey->pointer(),
        ));
    }

    public static function unreadableFile(string $keyFilePath): self
    {
        return new self(sprintf(
            'The key file "%s" cannot be read: check that it is a regular file and that the user running the application can read it.',
            $keyFilePath,
        ));
    }
}
