<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationFailure;

final readonly class BackupDestinationSynchronizationOutcome
{
    /**
     * @param string $describedDestination BackupDestination::describe()
     * @param bool $finished false when the time budget stopped the run before this destination was done
     */
    public function __construct(
        public string $describedDestination,
        public int $sentCount,
        public int $deletedCount,
        public ?BackupDestinationFailure $failure,
        public bool $finished,
    ) {
    }

    /**
     * Adds the counts of a later pass on the same destination; its failure and its end replace these ones.
     */
    public function combineWithLaterPass(self $laterPassOutcome): self
    {
        return new self(
            $this->describedDestination,
            $this->sentCount + $laterPassOutcome->sentCount,
            $this->deletedCount + $laterPassOutcome->deletedCount,
            $laterPassOutcome->failure,
            $laterPassOutcome->finished,
        );
    }
}
