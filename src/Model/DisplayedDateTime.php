<?php

declare(strict_types=1);

namespace App\Model;

use DateTimeImmutable;
use DateTimeZone;

final class DisplayedDateTime
{
    public const string FORMAT = 'd/m/Y H:i:s';

    public static function formatInTimeZone(DateTimeImmutable $date, DateTimeZone $timeZone): string
    {
        return $date->setTimezone($timeZone)->format(self::FORMAT);
    }
}
