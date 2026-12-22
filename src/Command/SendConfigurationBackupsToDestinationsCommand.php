<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\BackupDestinationSynchronizationRunStatus;
use App\Enum\BackupDestinationSynchronizationStatus;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Model\BackupDestinationSynchronizationResult;
use App\Service\BackupDestinationSynchronizer;
use Closure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Exits with 1 when a destination failed, so a cron job on the host sees it.
 */
#[AsCommand(name: 'app:backup:send-to-destinations', description: 'Sends the missing backups to each destination of GEOLOC_BACKUP_DESTINATIONS and GEOLOC_BACKUP_EMAIL_RECIPIENTS and deletes there the backups beyond the retention')]
final readonly class SendConfigurationBackupsToDestinationsCommand
{
    /**
     * @param Closure(): BackupDestinationSynchronizer $backupDestinationSynchronizerProvider
     */
    public function __construct(
        private DatabaseModeRequirement $databaseModeRequirement,
        #[AutowireServiceClosure(BackupDestinationSynchronizer::class)]
        private Closure $backupDestinationSynchronizerProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if ($this->databaseModeRequirement->refuses($io, 'json mode: the configuration is GEOLOC_OBJECTS itself, there is no backup to send.')) {
            return Command::FAILURE;
        }

        $runResult = ($this->backupDestinationSynchronizerProvider)()->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        return match ($runResult->status) {
            BackupDestinationSynchronizationRunStatus::NoDestination => $this->reportNoDestination($io),
            BackupDestinationSynchronizationRunStatus::InvalidConfiguration => $this->reportInvalidConfiguration($io, (string) $runResult->invalidConfigurationMessage),
            BackupDestinationSynchronizationRunStatus::AlreadyRunning => $this->reportFailure($io->getErrorStyle(), 'Another send to the destinations is running: the backups were not sent. Run the command again once it has ended.'),
            BackupDestinationSynchronizationRunStatus::Failed => $this->reportFailure($io->getErrorStyle(), 'The backups were not sent: the error is logged.'),
            BackupDestinationSynchronizationRunStatus::Ran => $this->reportDestinationResults($io, $runResult->destinationResults),
        };
    }

    private function reportNoDestination(SymfonyStyle $io): int
    {
        $io->note('GEOLOC_BACKUP_DESTINATIONS and GEOLOC_BACKUP_EMAIL_RECIPIENTS are empty: there is no destination to send the backups to.');

        // No destination is a valid setup: nothing was asked, so nothing failed.
        return Command::SUCCESS;
    }

    private function reportInvalidConfiguration(SymfonyStyle $io, string $message): int
    {
        CommandOutput::writeErrorLine($io, $message);

        return Command::FAILURE;
    }

    private function reportFailure(SymfonyStyle $errorIo, string $message): int
    {
        CommandOutput::writeErrorBlock($errorIo, $message);

        return Command::FAILURE;
    }

    /**
     * @param list<BackupDestinationSynchronizationResult> $synchronizationResults
     */
    private function reportDestinationResults(SymfonyStyle $io, array $synchronizationResults): int
    {
        $errorIo = $io->getErrorStyle();
        $incompleteResultCount = 0;
        foreach ($synchronizationResults as $synchronizationResult) {
            $escapedResultLine = OutputFormatter::escape($this->describeResult($synchronizationResult));
            if ($this->isComplete($synchronizationResult)) {
                $io->text($escapedResultLine);

                continue;
            }

            $errorIo->text($escapedResultLine);
            ++$incompleteResultCount;
        }

        if ($incompleteResultCount > 0) {
            return $this->reportFailure($errorIo, sprintf('%d destination(s) did not receive every backup: the errors are logged.', $incompleteResultCount));
        }

        $io->success('Every destination holds the backups.');

        return Command::SUCCESS;
    }

    private function describeResult(BackupDestinationSynchronizationResult $synchronizationResult): string
    {
        return match ($synchronizationResult->status) {
            BackupDestinationSynchronizationStatus::Succeeded => sprintf(
                '%s: %d sent, %d deleted',
                $synchronizationResult->describedDestination,
                $synchronizationResult->sentCount,
                $synchronizationResult->deletedCount,
            ),
            BackupDestinationSynchronizationStatus::Failed => sprintf(
                '%s: failed (%s)',
                $synchronizationResult->describedDestination,
                $synchronizationResult->failure?->value,
            ),
            BackupDestinationSynchronizationStatus::StoppedByTimeBudget => sprintf(
                '%s: stopped by the time budget, the next run continues',
                $synchronizationResult->describedDestination,
            ),
            BackupDestinationSynchronizationStatus::MissedBackupRecordedDuringRun => sprintf(
                '%s: %d sent, %d deleted, a backup recorded during the send is missing, the next run sends it',
                $synchronizationResult->describedDestination,
                $synchronizationResult->sentCount,
                $synchronizationResult->deletedCount,
            ),
        };
    }

    private function isComplete(BackupDestinationSynchronizationResult $synchronizationResult): bool
    {
        return match ($synchronizationResult->status) {
            BackupDestinationSynchronizationStatus::Succeeded => true,
            BackupDestinationSynchronizationStatus::Failed,
            BackupDestinationSynchronizationStatus::StoppedByTimeBudget,
            BackupDestinationSynchronizationStatus::MissedBackupRecordedDuringRun => false,
        };
    }
}
