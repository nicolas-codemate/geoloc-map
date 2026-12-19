<?php

declare(strict_types=1);

namespace App\Enum;

use App\Model\BackupTimeLimits;

enum BackupDestinationSynchronizationTrigger: string
{
    case AfterRecording = 'after-recording';
    case Scheduled = 'scheduled';
    case Manual = 'manual';

    /**
     * After a recording, the synchronization runs at the end of a web request or a command: it never waits for another run.
     */
    public function getLockMaximumWaitInSeconds(): int
    {
        return match ($this) {
            self::AfterRecording => 0,
            self::Scheduled, self::Manual => BackupTimeLimits::DESTINATION_SYNCHRONIZATION_LOCK_MAXIMUM_WAIT_IN_SECONDS,
        };
    }

    /**
     * Null when the run has no time limit: the scheduler and the command run in the CLI.
     */
    public function getTimeBudgetInSeconds(): ?int
    {
        return match ($this) {
            self::AfterRecording => BackupTimeLimits::TIME_BUDGET_AFTER_RECORDING_IN_SECONDS,
            self::Scheduled, self::Manual => null,
        };
    }
}
