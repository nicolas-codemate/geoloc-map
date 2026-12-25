<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;
use Throwable;

class UnreadableEncryptedFileException extends RuntimeException
{
    public static function cannotBeDecrypted(string $encryptedFilePath, Throwable $previous): self
    {
        return new self(
            sprintf('Encrypted file "%s" cannot be decrypted: it is altered, truncated, not an encrypted file, or encrypted with another key.', $encryptedFilePath),
            previous: $previous,
        );
    }

    public static function cannotBeRead(string $encryptedFilePath, Throwable $previous): self
    {
        return new self(
            sprintf('Encrypted file "%s" cannot be read: it is missing, is a directory, or its permissions refuse reading.', $encryptedFilePath),
            previous: $previous,
        );
    }
}
