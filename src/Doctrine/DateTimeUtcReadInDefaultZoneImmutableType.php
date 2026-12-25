<?php

declare(strict_types=1);

namespace App\Doctrine;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeUtcImmutableType;

/**
 * Stored in UTC like its parent, but read back in the default zone: the hours shown and the time rules are wall times of that zone.
 */
final class DateTimeUtcReadInDefaultZoneImmutableType extends DateTimeUtcImmutableType
{
    public const string NAME = 'datetime_utc_read_in_default_zone_immutable';

    /**
     * @return DateTimeImmutable|null
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        $instantInUtc = parent::convertToPHPValue($value, $platform);

        return $instantInUtc?->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }
}
