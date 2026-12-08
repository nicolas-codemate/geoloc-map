<?php

declare(strict_types=1);

namespace App\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;

trait UtcDateTrait
{
    private static function createUtcDate(string $dateInUtc): DateTimeImmutable
    {
        return new DateTimeImmutable($dateInUtc, new DateTimeZone('UTC'));
    }
}
