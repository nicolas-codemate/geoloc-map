<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationSynchronizationOutcomeStatus;

final readonly class BackupDestinationSynchronizationOutcome
{
    /**
     * @param string $describedDestination BackupDestination::describe()
     * @param BackupDestinationFailure|null $failure the cause of a Failed status, null with any other status
     */
    private function __construct(
        public string $describedDestination,
        public int $sentCount,
        public int $deletedCount,
        public BackupDestinationSynchronizationOutcomeStatus $status,
        public ?BackupDestinationFailure $failure,
    ) {
    }

    public static function succeeded(string $describedDestination, int $sentCount, int $deletedCount): self
    {
        return new self($describedDestination, $sentCount, $deletedCount, BackupDestinationSynchronizationOutcomeStatus::Succeeded, null);
    }

    public static function failed(string $describedDestination, int $sentCount, int $deletedCount, BackupDestinationFailure $failure): self
    {
        return new self($describedDestination, $sentCount, $deletedCount, BackupDestinationSynchronizationOutcomeStatus::Failed, $failure);
    }

    /**
     * The time budget stopped the run before this destination was done.
     */
    public static function stoppedByTimeBudget(string $describedDestination, int $sentCount, int $deletedCount): self
    {
        return new self($describedDestination, $sentCount, $deletedCount, BackupDestinationSynchronizationOutcomeStatus::StoppedByTimeBudget, null);
    }

    /**
     * A snapshot was recorded after the last pass listed the local ones: the destination does not hold it.
     */
    public static function missedBackupRecordedDuringRun(string $describedDestination, int $sentCount, int $deletedCount): self
    {
        return new self($describedDestination, $sentCount, $deletedCount, BackupDestinationSynchronizationOutcomeStatus::MissedBackupRecordedDuringRun, null);
    }

    /**
     * Adds the counts of a later pass on the same destination; its status and its failure replace these ones.
     */
    public function combineWithLaterPass(self $laterPassOutcome): self
    {
        return new self(
            $this->describedDestination,
            $this->sentCount + $laterPassOutcome->sentCount,
            $this->deletedCount + $laterPassOutcome->deletedCount,
            $laterPassOutcome->status,
            $laterPassOutcome->failure,
        );
    }
}
