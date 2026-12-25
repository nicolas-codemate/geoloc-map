<?php

declare(strict_types=1);

namespace App\Exception;

use InvalidArgumentException;

class InvalidBackupScheduleException extends InvalidArgumentException implements ConfigurationErrorInterface
{
    public static function notACronExpression(string $configuredValue): self
    {
        return new self(sprintf('GEOLOC_BACKUP_SCHEDULE is "%s": a cron expression is expected, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server). It sets when the scheduler service writes a configuration backup.', $configuredValue));
    }

    public static function neverRuns(string $configuredValue): self
    {
        return new self(sprintf('GEOLOC_BACKUP_SCHEDULE is "%s": this cron expression matches no date, such as 31 February, so the scheduler service would never write a configuration backup. Give a date that exists, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server).', $configuredValue));
    }
}
