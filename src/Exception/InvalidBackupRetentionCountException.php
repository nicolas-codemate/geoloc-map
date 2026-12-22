<?php

declare(strict_types=1);

namespace App\Exception;

use InvalidArgumentException;

class InvalidBackupRetentionCountException extends InvalidArgumentException implements ConfigurationErrorInterface
{
    public static function notAWholeNumberOfAtLeastTwo(string $configuredValue): self
    {
        return new self(sprintf('GEOLOC_BACKUP_RETENTION_COUNT is "%s": a whole number of 2 or more is expected (default 30). It is the number of configuration backups kept in GEOLOC_DATA_DIR/backups; a restore writes two of them.', $configuredValue));
    }
}
