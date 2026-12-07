<?php

declare(strict_types=1);

namespace App\Service;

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
        return $this->createdAt->setTimezone($timeZone)->format('d/m/Y H:i:s');
    }
}
