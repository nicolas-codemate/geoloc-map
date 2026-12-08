<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\BackupDestinationSynchronizationOutcomeStatus;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\ConfigurationSource;
use App\Exception\InvalidBackupDestinationException;
use App\Model\BackupDestinationSynchronizationOutcome;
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
        private string $configuredSourceValue,
        #[AutowireServiceClosure(ConfiguredBackupDestinations::class)]
        private Closure $configuredBackupDestinationsProvider,
        #[AutowireServiceClosure(BackupDestinationSynchronizer::class)]
        private Closure $backupDestinationSynchronizerProvider,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $configurationSource = ConfigurationSource::fromEnvironmentValue($this->configuredSourceValue);
        if (!$configurationSource->storesConfigurationInDatabase()) {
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

        $outcomes = ($this->backupDestinationSynchronizerProvider)()->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        if ([] === $outcomes) {
            $io->error('The backups were not sent: the error is logged.');

            return Command::FAILURE;
        }

        $incompleteOutcomeCount = 0;
        foreach ($outcomes as $outcome) {
            $io->text(OutputFormatter::escape($this->describeOutcome($outcome)));
            if (!$this->isComplete($outcome)) {
                ++$incompleteOutcomeCount;
            }
        }

        if ($incompleteOutcomeCount > 0) {
            $io->error(sprintf('%d destination(s) did not receive every backup: the errors are logged.', $incompleteOutcomeCount));

            return Command::FAILURE;
        }

        $io->success('Every destination holds the backups.');

        return Command::SUCCESS;
    }

    private function describeOutcome(BackupDestinationSynchronizationOutcome $outcome): string
    {
        return match ($outcome->status) {
            BackupDestinationSynchronizationOutcomeStatus::Succeeded => sprintf(
                '%s: %d sent, %d deleted',
                $outcome->describedDestination,
                $outcome->sentCount,
                $outcome->deletedCount,
            ),
            BackupDestinationSynchronizationOutcomeStatus::Failed => sprintf(
                '%s: failed (%s)',
                $outcome->describedDestination,
                $outcome->failure?->value,
            ),
            BackupDestinationSynchronizationOutcomeStatus::StoppedByTimeBudget => sprintf(
                '%s: stopped by the time budget, the next run continues',
                $outcome->describedDestination,
            ),
            BackupDestinationSynchronizationOutcomeStatus::MissedBackupRecordedDuringRun => sprintf(
                '%s: %d sent, %d deleted, a backup recorded during the send is missing, the next run sends it',
                $outcome->describedDestination,
                $outcome->sentCount,
                $outcome->deletedCount,
            ),
        };
    }

    private function isComplete(BackupDestinationSynchronizationOutcome $outcome): bool
    {
        return match ($outcome->status) {
            BackupDestinationSynchronizationOutcomeStatus::Succeeded => true,
            BackupDestinationSynchronizationOutcomeStatus::Failed,
            BackupDestinationSynchronizationOutcomeStatus::StoppedByTimeBudget,
            BackupDestinationSynchronizationOutcomeStatus::MissedBackupRecordedDuringRun => false,
        };
    }
}
