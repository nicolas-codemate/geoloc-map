<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationFailure;

final readonly class BackupDestinationSynchronizationOutcome
{
    /**
     * @param string $describedDestination BackupDestination::describe()
     * @param bool $finished false when the time budget stopped the run before this destination was done
     * @param bool $missedBackupRecordedDuringThePass true when a snapshot was recorded after the pass listed the local ones: the destination does not hold it
     */
    public function __construct(
        public string $describedDestination,
        public int $sentCount,
        public int $deletedCount,
        public ?BackupDestinationFailure $failure,
        public bool $finished,
        public bool $missedBackupRecordedDuringThePass = false,
    ) {
    }

    /**
     * Adds the counts of a later pass on the same destination; its failure, its end and its missed snapshot replace these ones.
     */
    public function combineWithLaterPass(self $laterPassOutcome): self
    {
        return new self(
            $this->describedDestination,
            $this->sentCount + $laterPassOutcome->sentCount,
            $this->deletedCount + $laterPassOutcome->deletedCount,
            $laterPassOutcome->failure,
            $laterPassOutcome->finished,
            $laterPassOutcome->missedBackupRecordedDuringThePass,
        );
    }
}
