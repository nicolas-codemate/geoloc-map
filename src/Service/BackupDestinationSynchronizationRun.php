<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupDestination;
use App\Model\BackupDestinationTimeBudget;

/**
 * What the passes of one synchronization run share. A new object per run: the synchronizer services keep nothing between runs.
 */
final class BackupDestinationSynchronizationRun
{
    /**
     * @var array<string, BackupDestinationRemoteDirectory>
     */
    private array $remoteDirectoriesByDescribedDestination = [];

    public function __construct(
        public readonly BackupDestinationStatusesOfRun $statusesOfRun,
        public readonly int $retentionCount,
        public readonly BackupDestinationTimeBudget $timeBudget,
    ) {
    }

    /**
     * One remote directory per destination for the whole run: it connects once, whatever the number of passes.
     */
    public function findOrCreateRemoteDirectory(
        BackupDestination $destination,
        BackupDestinationFilesystemAdapterFactoryInterface $backupDestinationFilesystemAdapterFactory,
    ): BackupDestinationRemoteDirectory {
        $describedDestination = $destination->describe();

        return $this->remoteDirectoriesByDescribedDestination[$describedDestination] ??= new BackupDestinationRemoteDirectory($destination, $backupDestinationFilesystemAdapterFactory);
    }
}
