<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationSynchronizationRunStatus;

final readonly class BackupDestinationSynchronizationRunResult
{
    /**
     * @param list<BackupDestinationSynchronizationResult> $destinationResults one per destination, in configuration order; empty unless the status is Ran
     * @param string|null $invalidConfigurationMessage the message of the InvalidConfiguration status, null with any other status
     */
    private function __construct(
        public BackupDestinationSynchronizationRunStatus $status,
        public array $destinationResults,
        public ?string $invalidConfigurationMessage,
    ) {
    }

    public static function noDestination(): self
    {
        return new self(BackupDestinationSynchronizationRunStatus::NoDestination, [], null);
    }

    public static function invalidConfiguration(string $invalidConfigurationMessage): self
    {
        return new self(BackupDestinationSynchronizationRunStatus::InvalidConfiguration, [], $invalidConfigurationMessage);
    }

    /**
     * Another process holds the synchronization lock.
     */
    public static function alreadyRunning(): self
    {
        return new self(BackupDestinationSynchronizationRunStatus::AlreadyRunning, [], null);
    }

    /**
     * An error stopped the run before any destination result: it is logged.
     */
    public static function failed(): self
    {
        return new self(BackupDestinationSynchronizationRunStatus::Failed, [], null);
    }

    /**
     * @param list<BackupDestinationSynchronizationResult> $destinationResults
     */
    public static function ran(array $destinationResults): self
    {
        return new self(BackupDestinationSynchronizationRunStatus::Ran, $destinationResults, null);
    }
}
