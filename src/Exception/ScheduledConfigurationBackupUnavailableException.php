<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

class ScheduledConfigurationBackupUnavailableException extends RuntimeException
{
    public static function inJsonMode(): self
    {
        return new self('GEOLOC_CONFIG_STORAGE is json: scheduled backups need database mode, there is no database to back up. Remove the scheduler service or switch to database mode.');
    }
}
