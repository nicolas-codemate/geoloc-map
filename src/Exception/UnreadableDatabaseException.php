<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;
use Throwable;

/**
 * The message never quotes the driver message: the base file path is enough to act on.
 */
class UnreadableDatabaseException extends RuntimeException
{
    public static function cannotBeQueried(string $databaseFilePath, Throwable $previous): self
    {
        return new self(
            sprintf('The database "%s" cannot be read: check that it is a SQLite base, that it is not damaged and that the user running the application can read and write it.', $databaseFilePath),
            previous: $previous,
        );
    }
}
