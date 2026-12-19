<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\ConfigurationBackupReason;
use DateTimeImmutable;
use DateTimeZone;

final readonly class ConfigurationBackup
{
    /**
     * @param string $id the file name without its extension, e.g. 20261207T090000.000000Z-modification-2maps
     * @param DateTimeImmutable $createdAt in UTC
     */
    public function __construct(
        public string $id,
        public DateTimeImmutable $createdAt,
        public ConfigurationBackupReason $reason,
        public int $mapCount,
        public int $sizeInBytes,
    ) {
    }

    public function formatCreatedAt(DateTimeZone $timeZone): string
    {
        return DisplayedDateTime::formatInTimeZone($this->createdAt, $timeZone);
    }

    public static function compareIdsInCreationOrder(string $firstBackupId, string $secondBackupId): int
    {
        // The id starts with a fixed-width UTC timestamp, so the id order is the creation order.
        return strcmp($firstBackupId, $secondBackupId);
    }
}
