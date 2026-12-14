<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\BackupDestinationSynchronizationStatus;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\ConfigurationStorageMode;
use App\Exception\InvalidBackupDestinationException;
use App\Model\BackupDestinationSynchronizationResult;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfiguredBackupDestinations;
use Closure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Exits with 1 when a destination failed, so a cron job on the host sees it.
 */
#[AsCommand(name: 'app:backup:send-to-destinations', description: 'Sends the missing backups to each destination of GEOLOC_BACKUP_DESTINATIONS and GEOLOC_BACKUP_EMAIL_RECIPIENTS and deletes there the backups beyond the retention')]
final readonly class SendConfigurationBackupsToDestinationsCommand
{
    /**
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     * @param Closure(): BackupDestinationSynchronizer $backupDestinationSynchronizerProvider
     */
    public function __construct(
        #[Autowire(env: 'GEOLOC_CONFIG_STORAGE')]
        private string $configuredStorageModeValue,
        #[AutowireServiceClosure(ConfiguredBackupDestinations::class)]
        private Closure $configuredBackupDestinationsProvider,
        #[AutowireServiceClosure(BackupDestinationSynchronizer::class)]
        private Closure $backupDestinationSynchronizerProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $configurationStorageMode = ConfigurationStorageMode::fromEnvironmentValue($this->configuredStorageModeValue);
        if (!$configurationStorageMode->storesConfigurationInDatabase()) {
            $io->error('json mode: the configuration is GEOLOC_OBJECTS itself, there is no backup to send.');

            return Command::FAILURE;
        }

        try {
            $destinations = ($this->configuredBackupDestinationsProvider)()->resolve();
        } catch (InvalidBackupDestinationException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if ([] === $destinations) {
            $io->note('GEOLOC_BACKUP_DESTINATIONS and GEOLOC_BACKUP_EMAIL_RECIPIENTS are empty: there is no destination to send the backups to.');

            return Command::SUCCESS;
        }

        $synchronizationResults = ($this->backupDestinationSynchronizerProvider)()->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        if ([] === $synchronizationResults) {
            $io->error('The backups were not sent: the error is logged.');

            return Command::FAILURE;
        }

        $incompleteResultCount = 0;
        foreach ($synchronizationResults as $synchronizationResult) {
            $io->text(OutputFormatter::escape($this->describeResult($synchronizationResult)));
            if (!$this->isComplete($synchronizationResult)) {
                ++$incompleteResultCount;
            }
        }

        if ($incompleteResultCount > 0) {
            $io->error(sprintf('%d destination(s) did not receive every backup: the errors are logged.', $incompleteResultCount));

            return Command::FAILURE;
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
