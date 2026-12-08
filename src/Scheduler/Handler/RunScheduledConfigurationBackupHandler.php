<?php

declare(strict_types=1);

namespace App\Scheduler\Handler;

use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Scheduler\ConfigurationBackupScheduleProvider;
use App\Scheduler\Message\RunScheduledConfigurationBackup;
use App\Service\BackupDestinationSynchronizationRequest;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfigurationBackupRecorder;
use App\Service\ConfigurationBackupRecording;
use App\Service\ScheduledConfigurationBackupRun;
use App\Service\ScheduledConfigurationBackupRunStore;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

#[AsMessageHandler]
#[WithMonologChannel('scheduled_backup')]
final readonly class RunScheduledConfigurationBackupHandler
{
    public function __construct(
        private ConfigurationBackupRecorder $configurationBackupRecorder,
        private ScheduledConfigurationBackupRunStore $scheduledConfigurationBackupRunStore,
        private ConfigurationBackupScheduleProvider $configurationBackupScheduleProvider,
        private BackupDestinationSynchronizationRequest $backupDestinationSynchronizationRequest,
        private BackupDestinationSynchronizer $backupDestinationSynchronizer,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: a scheduler transport refuses a retry and no failure transport is set, so an exception would only stop the worker.
     */
    public function __invoke(RunScheduledConfigurationBackup $message): void
    {
        // The worker keeps one EntityManager for every run: an object read by an earlier run would be exported with its old values.
        $this->entityManager->clear();

        $ranAt = $this->clock->now();
        $recording = $this->configurationBackupRecorder->record(ConfigurationBackupReason::Scheduled);

        $this->storeRun($ranAt, $recording->status);
        $this->logger->info($this->describeRecording($recording));

        // The send below replaces the one the recording asked for: left in place, the request would start a second send when the worker stops.
        $this->backupDestinationSynchronizationRequest->takeRequest();

        // Runs whatever the recording gave, so a destination that failed at an earlier run gets the snapshots it missed.
        $this->backupDestinationSynchronizer->synchronize(BackupDestinationSynchronizationTrigger::Scheduled);
    }

    private function storeRun(DateTimeImmutable $ranAt, ConfigurationBackupRecordingStatus $status): void
    {
        try {
            $configurationBackupTrigger = $this->configurationBackupScheduleProvider->getConfigurationBackupTrigger();
            $nextRunAt = $configurationBackupTrigger->getNextRunDate($ranAt)
                ?? throw new LogicException('A cron expression always has a next run date.');

            $this->scheduledConfigurationBackupRunStore->save(new ScheduledConfigurationBackupRun($ranAt, $status, $nextRunAt, (string) $configurationBackupTrigger));
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Scheduled configuration backup: the result could not be stored: %s: %s',
                $exception::class,
                $exception->getMessage(),
            ));
        }
    }

    private function describeRecording(ConfigurationBackupRecording $recording): string
    {
        if (null === $recording->backup) {
            return sprintf('Scheduled configuration backup ran: %s', $recording->status->value);
        }

        return sprintf('Scheduled configuration backup ran: %s, backup "%s"', $recording->status->value, $recording->backup->id);
    }
}
