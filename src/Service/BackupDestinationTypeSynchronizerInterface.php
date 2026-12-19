<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupDestination;
use App\Model\BackupDestinationSynchronizationResult;
use App\Model\ConfigurationBackup;

interface BackupDestinationTypeSynchronizerInterface
{
    /**
     * Never throws. Saves the status of a failed or stopped attempt at once: the caller saves the status of a success once the pass has ended.
     *
     * @param array<string, ConfigurationBackup> $localBackupsById newest first
     */
    public function synchronizeDuringPass(
        BackupDestination $destination,
        BackupDestinationSynchronizationRun $run,
        array $localBackupsById,
    ): BackupDestinationSynchronizationResult;
}
