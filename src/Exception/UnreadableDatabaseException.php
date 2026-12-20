<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

/**
 * Carries neither the driver message nor the driver exception as previous, which the error log would write in full: the base file path is enough to act on.
 */
class UnreadableDatabaseException extends RuntimeException
{
    public static function cannotBeQueried(string $databaseFilePath): self
    {
        return new self(
            sprintf('The database "%s" cannot be read: check that it is a SQLite base, that it is not damaged and that the user running the application can read and write it.', $databaseFilePath),
        );
    }
}
