<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationType;

/**
 * What the "Sauvegardes" page shows of a destination: never its connection settings, which hold the credentials.
 */
final readonly class BackupDestinationOverview
{
    /**
     * @param int $position 1 for the first entry of GEOLOC_BACKUP_DESTINATIONS
     * @param BackupDestinationStatus|null $status null when no send was ever attempted
     */
    public function __construct(
        public int $position,
        public BackupDestinationType $type,
        public string $displayedHost,
        public string $displayedPath,
        public ?BackupDestinationStatus $status,
    ) {
    }
}
