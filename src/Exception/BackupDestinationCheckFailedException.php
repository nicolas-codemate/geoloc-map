<?php

declare(strict_types=1);

namespace App\Exception;

use App\Enum\BackupDestinationFailure;
use RuntimeException;

/**
 * A check made by the application itself on a destination, where the storage library reports no error.
 */
class BackupDestinationCheckFailedException extends RuntimeException
{
    private function __construct(string $message, public readonly BackupDestinationFailure $failure)
    {
        parent::__construct($message);
    }

    public static function rootDirectoryNotFound(): self
    {
        return new self('The configured directory does not exist on the backup destination.', BackupDestinationFailure::DirectoryNotFound);
    }

    /**
     * The SFTP adapter ignores a refused delete and lists nothing when the listing fails, so only a new listing tells.
     */
    public static function operationsNotConfirmedByListing(): self
    {
        return new self('The listing of the backup destination does not show the files sent with their size, or still shows the files deleted.', BackupDestinationFailure::PermissionDenied);
    }
}
