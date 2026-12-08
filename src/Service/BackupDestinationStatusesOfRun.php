<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupDestinationStatus;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * The statuses of the configured destinations during one synchronization run, kept in memory.
 * The run holds the destination synchronization lock, so no other process writes the status file meanwhile.
 */
final class BackupDestinationStatusesOfRun
{
    /**
     * @param array<string, ?BackupDestinationStatus> $statusesByDescribedDestination one entry per configured destination, in configuration order; null when no send was ever attempted
     * @param array<string, string> $statusFileKeysByDescribedDestination BackupDestination::getStatusFileKey() of each configured destination
     * @param array<string, BackupDestinationStatus> $statusesOfUnconfiguredDestinationsByStatusFileKey the stored statuses of the destinations this container does not configure
     */
    public function __construct(
        private readonly BackupDestinationStatusStore $backupDestinationStatusStore,
        private array $statusesByDescribedDestination,
        private readonly array $statusFileKeysByDescribedDestination,
        private readonly array $statusesOfUnconfiguredDestinationsByStatusFileKey,
    ) {
    }

    /**
     * Returns null when no send to the destination was ever attempted.
     */
    public function find(string $describedDestination): ?BackupDestinationStatus
    {
        return $this->statusesByDescribedDestination[$describedDestination] ?? null;
    }

    /**
     * Writes the status file at once: the statuses of the configured destinations, in configuration order, then the stored statuses of the others, unchanged.
     *
     * @throws IOException
     */
    public function saveOne(string $describedDestination, BackupDestinationStatus $status): void
    {
        $this->statusesByDescribedDestination[$describedDestination] = $status;

        $statusesByStatusFileKey = [];
        foreach (array_filter($this->statusesByDescribedDestination) as $statusDescribedDestination => $statusToSave) {
            $statusesByStatusFileKey[$this->statusFileKeysByDescribedDestination[$statusDescribedDestination]] = $statusToSave;
        }

        $this->backupDestinationStatusStore->saveAll([...$statusesByStatusFileKey, ...$this->statusesOfUnconfiguredDestinationsByStatusFileKey]);
    }
}
