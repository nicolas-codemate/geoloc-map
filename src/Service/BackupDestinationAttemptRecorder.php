<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\BackupDestinationStatus;
use App\Model\BackupDestinationSynchronizationResult;
use App\Model\BackupDestinationTimeBudget;
use App\Security\ThrowableLogDescriber;
use DateTimeImmutable;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Throwable;

/**
 * Saves in the status file, and logs, the outcome of one attempt on one destination.
 */
#[WithMonologChannel('backup_destination')]
final readonly class BackupDestinationAttemptRecorder
{
    public function __construct(
        private BackupDestinationFailureClassifier $backupDestinationFailureClassifier,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Reads the status at this moment: an e-mail destination has saved the id of each backup it sent since the run started.
     */
    public function recordStoppedByTimeBudget(
        string $describedDestination,
        BackupDestinationStatusesOfRun $statusesOfRun,
        int $sentCount,
        int $deletedCount,
    ): BackupDestinationSynchronizationResult {
        $currentStatus = $statusesOfRun->find($describedDestination) ?? BackupDestinationStatus::neverAttempted();
        $this->saveStatus($statusesOfRun, $describedDestination, $currentStatus->withInterruptedAttempt($this->clock->now()));

        return BackupDestinationSynchronizationResult::stoppedByTimeBudget($describedDestination, $sentCount, $deletedCount);
    }

    /**
     * Reads the status at this moment, like recordStoppedByTimeBudget().
     */
    public function recordFailure(
        string $describedDestination,
        BackupDestinationStatusesOfRun $statusesOfRun,
        Throwable $failureCause,
        int $sentCount,
        int $deletedCount,
    ): BackupDestinationSynchronizationResult {
        $failure = $this->backupDestinationFailureClassifier->classify($failureCause);
        $this->logger->error(sprintf(
            'Backup destination "%s" failed: %s (%s)',
            $describedDestination,
            $failure->value,
            ThrowableLogDescriber::describe($failureCause),
        ));

        $currentStatus = $statusesOfRun->find($describedDestination) ?? BackupDestinationStatus::neverAttempted();
        $this->saveStatus($statusesOfRun, $describedDestination, $currentStatus->withFailure($this->clock->now(), $failure));

        return BackupDestinationSynchronizationResult::failed($describedDestination, $sentCount, $deletedCount, $failure);
    }

    /**
     * A destination that holds every backup listed before the pass is a success only when no backup was recorded during the pass:
     * a success would cover a backup that the destination does not hold.
     */
    public function recordSuccessUnlessBackupWasRecorded(
        BackupDestinationSynchronizationResult $succeededPassResult,
        DateTimeImmutable $attemptedAt,
        bool $backupWasRecordedDuringThePass,
        BackupDestinationStatusesOfRun $statusesOfRun,
    ): BackupDestinationSynchronizationResult {
        $describedDestination = $succeededPassResult->describedDestination;
        $previousStatus = $statusesOfRun->find($describedDestination) ?? BackupDestinationStatus::neverAttempted();

        if ($backupWasRecordedDuringThePass) {
            $this->saveStatus($statusesOfRun, $describedDestination, $previousStatus->withMissedBackupRecordedDuringAttempt($attemptedAt));

            return BackupDestinationSynchronizationResult::missedBackupRecordedDuringRun(
                $describedDestination,
                $succeededPassResult->sentCount,
                $succeededPassResult->deletedCount,
            );
        }

        $this->saveStatus($statusesOfRun, $describedDestination, $previousStatus->withSuccess($attemptedAt));

        return $succeededPassResult;
    }

    public function saveStatus(BackupDestinationStatusesOfRun $statusesOfRun, string $describedDestination, BackupDestinationStatus $status): void
    {
        try {
            $statusesOfRun->saveOne($describedDestination, $status);
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Backup destination "%s": the send result could not be saved (%s)',
                $describedDestination,
                ThrowableLogDescriber::describe($exception),
            ));
        }
    }

    public function logTimeBudgetSpent(string $describedDestination, BackupDestinationTimeBudget $timeBudget): void
    {
        $this->logger->warning(sprintf(
            'Backup destination "%s": time budget of %d s spent, the next run continues',
            $describedDestination,
            $timeBudget->seconds,
        ));
    }
}
