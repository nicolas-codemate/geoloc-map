<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\InvalidBackupScheduleException;
use App\Model\DisplayedDateTime;
use App\Model\ScheduledConfigurationBackupRun;
use App\Scheduler\ConfigurationBackupScheduleProvider;
use App\Security\ThrowableLogDescriber;
use App\Service\ScheduledConfigurationBackupRunStore;
use Closure;
use DateTimeImmutable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Throwable;

/**
 * Builds the schedule as the scheduler service does, so a bad GEOLOC_BACKUP_SCHEDULE or json mode stops that service at its start.
 */
#[AsCommand(name: 'app:backup:check-schedule', description: 'Checks GEOLOC_CONFIG_STORAGE and GEOLOC_BACKUP_SCHEDULE for the scheduler service and prints the next scheduled backup')]
final readonly class CheckConfigurationBackupScheduleCommand
{
    /**
     * @param Closure(): ScheduledConfigurationBackupRunStore $scheduledConfigurationBackupRunStoreProvider
     */
    public function __construct(
        private DatabaseModeRequirement $databaseModeRequirement,
        private ConfigurationBackupScheduleProvider $configurationBackupScheduleProvider,
        #[AutowireServiceClosure(ScheduledConfigurationBackupRunStore::class)]
        private Closure $scheduledConfigurationBackupRunStoreProvider,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Stores the next expected run for the "Sauvegardes" page, unless it is stored for the same schedule. Passed by the scheduler service only')]
        bool $recordWorkerStart = false,
    ): int {
        if ($this->databaseModeRequirement->refuses($io, 'GEOLOC_CONFIG_STORAGE is json: scheduled backups need database mode, there is no database to back up. Remove the scheduler service or switch to database mode.')) {
            return Command::FAILURE;
        }

        try {
            [$scheduleExpression, $nextRunAt] = $this->configurationBackupScheduleProvider->findNextRun($this->clock->now());
        } catch (InvalidBackupScheduleException $exception) {
            CommandOutput::writeErrorLine($io, $exception->getMessage());

            return Command::FAILURE;
        }

        if ($recordWorkerStart) {
            $this->storeExpectedRunUnlessStoredForTheSameSchedule($io, $scheduleExpression, $nextRunAt);
        }

        $io->writeln(OutputFormatter::escape(sprintf(
            'Scheduled backups: "%s", next run on %s (%s).',
            $scheduleExpression,
            $nextRunAt->format(DisplayedDateTime::FORMAT),
            $nextRunAt->getTimezone()->getName(),
        )));

        // A failure to store the expected run only warns: the scheduler service must still start.
        return Command::SUCCESS;
    }

    /**
     * Same schedule: the stored date stays, moving it would hide a run missed while the service was stopped.
     * Another schedule: the stored date belongs to the old one and is replaced.
     * The first read takes no lock, so a restart with the same schedule never waits; the replacement is built from a second read under the lock.
     */
    private function storeExpectedRunUnlessStoredForTheSameSchedule(SymfonyStyle $io, string $scheduleExpression, DateTimeImmutable $nextRunAt): void
    {
        $scheduledConfigurationBackupRunStore = ($this->scheduledConfigurationBackupRunStoreProvider)();
        $lastRun = $scheduledConfigurationBackupRunStore->findLast();
        if (self::isStoredForTheSameSchedule($lastRun, $scheduleExpression)) {
            return;
        }

        try {
            $scheduledConfigurationBackupRunStore->replaceLastRun(
                static function (?ScheduledConfigurationBackupRun $lastRunReadUnderTheLock) use ($scheduleExpression, $nextRunAt): ?ScheduledConfigurationBackupRun {
                    if (self::isStoredForTheSameSchedule($lastRunReadUnderTheLock, $scheduleExpression)) {
                        return null;
                    }

                    return new ScheduledConfigurationBackupRun($lastRunReadUnderTheLock?->ranAt, $lastRunReadUnderTheLock?->status, $nextRunAt, $scheduleExpression);
                },
            );
        } catch (Throwable $exception) {
            $warningPrefix = null === $lastRun
                ? 'The first expected run could not be stored, the "Sauvegardes" page shows the scheduled backups as not configured until the first run'
                : 'The expected run of the new schedule could not be stored, the "Sauvegardes" page keeps the date of the previous schedule until the next run';

            $io->warning(sprintf('%s: %s', $warningPrefix, ThrowableLogDescriber::describe($exception)));
        }
    }

    private static function isStoredForTheSameSchedule(?ScheduledConfigurationBackupRun $lastRun, string $scheduleExpression): bool
    {
        return null !== $lastRun && $lastRun->scheduleExpression === $scheduleExpression;
    }
}
