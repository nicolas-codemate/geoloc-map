<?php

declare(strict_types=1);

namespace App\Enum;

enum BackupDestinationSynchronizationTrigger: string
{
    case AfterRecording = 'after-recording';
    case Scheduled = 'scheduled';
    case Manual = 'manual';

    /**
     * After a recording, the synchronization runs at the end of a web request or a command: it never waits for another run.
     */
    public function waitsForTheLock(): bool
    {
        return match ($this) {
            self::AfterRecording => false,
            self::Scheduled, self::Manual => true,
        };
    }

    /**
     * Null when the run has no time limit: the scheduler and the command run in the CLI.
     */
    public function getTimeBudgetInSeconds(): ?int
    {
        return match ($this) {
            self::AfterRecording => 10,
            self::Scheduled, self::Manual => null,
        };
    }
}
