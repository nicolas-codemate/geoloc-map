<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupDestinationStatus;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * The statuses of the status file during one synchronization run, kept in memory.
 * The run holds the destination synchronization lock, so no other process writes the status file meanwhile.
 */
final class BackupDestinationStatusesOfRun
{
    /**
     * @param array<string, BackupDestinationStatus> $statusesByStatusFileKey every stored status, including those of the destinations this container does not configure
     * @param array<string, string> $statusFileKeysByDescribedDestination BackupDestination::getStatusFileKey() of each configured destination
     */
    public function __construct(
        private readonly BackupDestinationStatusStore $backupDestinationStatusStore,
        private array $statusesByStatusFileKey,
        private readonly array $statusFileKeysByDescribedDestination,
    ) {
    }

    /**
     * Returns null when no send to the destination was ever attempted.
     */
    public function find(string $describedDestination): ?BackupDestinationStatus
    {
        $statusFileKey = $this->statusFileKeysByDescribedDestination[$describedDestination] ?? null;
        if (null === $statusFileKey) {
            return null;
        }

        return $this->statusesByStatusFileKey[$statusFileKey] ?? null;
    }

    /**
     * Writes the status file at once, with the stored statuses of the other destinations unchanged.
     *
     * @throws IOException
     */
    public function saveOne(string $describedDestination, BackupDestinationStatus $status): void
    {
        $this->statusesByStatusFileKey[$this->statusFileKeysByDescribedDestination[$describedDestination]] = $status;

        $this->backupDestinationStatusStore->saveAll($this->statusesByStatusFileKey);
    }
}
