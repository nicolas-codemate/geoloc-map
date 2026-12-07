<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\InvalidBackupScheduleException;
use App\Exception\ScheduledConfigurationBackupUnavailableException;
use App\Scheduler\ConfigurationBackupScheduleProvider;
use App\Service\ScheduledConfigurationBackupRun;
use App\Service\ScheduledConfigurationBackupRunStore;
use Closure;
use DateTimeImmutable;
use LogicException;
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
#[AsCommand(name: 'app:backup:check-schedule', description: 'Checks GEOLOC_CONFIG_SOURCE and GEOLOC_BACKUP_SCHEDULE for the scheduler service and prints the next scheduled backup')]
final readonly class CheckConfigurationBackupScheduleCommand
{
    private const string DISPLAYED_DATE_FORMAT = 'd/m/Y H:i:s';

    /**
     * @param Closure(): ScheduledConfigurationBackupRunStore $scheduledConfigurationBackupRunStoreProvider
     */
    public function __construct(
        private ConfigurationBackupScheduleProvider $configurationBackupScheduleProvider,
        #[AutowireServiceClosure(ScheduledConfigurationBackupRunStore::class)]
        private Closure $scheduledConfigurationBackupRunStoreProvider,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Stores the first expected run for the "Sauvegardes" page, unless a run is already stored. Passed by the scheduler service only')]
        bool $recordWorkerStart = false,
    ): int {
        try {
            $configurationBackupTrigger = $this->configurationBackupScheduleProvider->getConfigurationBackupTrigger();
        } catch (InvalidBackupScheduleException|ScheduledConfigurationBackupUnavailableException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $nextRunAt = $configurationBackupTrigger->getNextRunDate($this->clock->now())
            ?? throw new LogicException('A cron expression always has a next run date.');

        if ($recordWorkerStart) {
            $this->storeFirstExpectedRunUnlessARunIsStored($io, $nextRunAt);
        }

        $io->writeln(OutputFormatter::escape(sprintf(
            'Scheduled backups: "%s", next run on %s (%s).',
            $configurationBackupTrigger,
            $nextRunAt->format(self::DISPLAYED_DATE_FORMAT),
            $nextRunAt->getTimezone()->getName(),
        )));

        return Command::SUCCESS;
    }

    /**
     * A restart keeps the stored expected run: moving it forward would hide a run missed while the service was stopped.
     */
    private function storeFirstExpectedRunUnlessARunIsStored(SymfonyStyle $io, DateTimeImmutable $nextRunAt): void
    {
        $scheduledConfigurationBackupRunStore = ($this->scheduledConfigurationBackupRunStoreProvider)();
        if (null !== $scheduledConfigurationBackupRunStore->findLast()) {
            return;
        }

        try {
            $scheduledConfigurationBackupRunStore->save(new ScheduledConfigurationBackupRun(null, null, $nextRunAt));
        } catch (Throwable $exception) {
            $io->warning(sprintf(
                'The first expected run could not be stored, the "Sauvegardes" page shows the scheduled backups as not configured until the first run: %s: %s',
                $exception::class,
                $exception->getMessage(),
            ));
        }
    }
}
