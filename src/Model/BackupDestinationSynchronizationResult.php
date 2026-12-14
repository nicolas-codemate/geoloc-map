<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationSynchronizationStatus;

final readonly class BackupDestinationSynchronizationResult
{
    /**
     * @param string $describedDestination BackupDestination::describe()
     * @param BackupDestinationFailure|null $failure the cause of a Failed status, null with any other status
     */
    private function __construct(
        public string $describedDestination,
        public int $sentCount,
        public int $deletedCount,
        public BackupDestinationSynchronizationStatus $status,
        public ?BackupDestinationFailure $failure,
    ) {
    }

    public static function succeeded(string $describedDestination, int $sentCount, int $deletedCount): self
    {
        return new self($describedDestination, $sentCount, $deletedCount, BackupDestinationSynchronizationStatus::Succeeded, null);
    }

    public static function failed(string $describedDestination, int $sentCount, int $deletedCount, BackupDestinationFailure $failure): self
    {
        return new self($describedDestination, $sentCount, $deletedCount, BackupDestinationSynchronizationStatus::Failed, $failure);
    }

    /**
     * The time budget stopped the run before this destination was done.
     */
    public static function stoppedByTimeBudget(string $describedDestination, int $sentCount, int $deletedCount): self
    {
        return new self($describedDestination, $sentCount, $deletedCount, BackupDestinationSynchronizationStatus::StoppedByTimeBudget, null);
    }

    /**
     * A snapshot was recorded after the last pass listed the local ones: the destination does not hold it.
     */
    public static function missedBackupRecordedDuringRun(string $describedDestination, int $sentCount, int $deletedCount): self
    {
        return new self($describedDestination, $sentCount, $deletedCount, BackupDestinationSynchronizationStatus::MissedBackupRecordedDuringRun, null);
    }

    /**
     * Adds the counts of a later pass on the same destination; its status and its failure replace these ones.
     */
    public function combineWithLaterPass(self $laterPassResult): self
    {
        return new self(
            $this->describedDestination,
            $this->sentCount + $laterPassResult->sentCount,
            $this->deletedCount + $laterPassResult->deletedCount,
            $laterPassResult->status,
            $laterPassResult->failure,
        );
    }
}
