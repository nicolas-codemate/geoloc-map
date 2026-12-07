<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;
use Throwable;

/**
 * Names the backup by its id only: its path never reaches a message.
 */
class UnreadableConfigurationBackupException extends RuntimeException
{
    public static function notFound(string $backupId): self
    {
        return new self(sprintf('Configuration backup "%s" does not exist.', $backupId));
    }

    public static function cannotBeRead(string $backupId, Throwable $previous): self
    {
        return new self(
            sprintf('Configuration backup "%s" cannot be read: check the permissions of the backups directory.', $backupId),
            previous: $previous,
        );
    }

    public static function cannotBeDecrypted(string $backupId, Throwable $previous): self
    {
        return new self(
            sprintf('Configuration backup "%s" cannot be decrypted: it is altered, truncated, or encrypted with another key than GEOLOC_ENCRYPTION_KEY.', $backupId),
            previous: $previous,
        );
    }
}
