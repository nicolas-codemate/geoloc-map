<?php

declare(strict_types=1);

namespace App\Scheduler\Handler;

use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\ConfigurationBackupReason;
use App\Enum\ConfigurationBackupRecordingStatus;
use App\Exception\InvalidEncryptionKeyException;
use App\Model\ConfigurationBackupRecordingResult;
use App\Model\ScheduledConfigurationBackupRun;
use App\Scheduler\ConfigurationBackupScheduleProvider;
use App\Scheduler\Message\RunScheduledConfigurationBackup;
use App\Security\ThrowableLogDescriber;
use App\Service\BackupDestinationSynchronizationRequest;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfigurationBackupRecorder;
use App\Service\GeolocEncryptionKeyChecker;
use App\Service\ScheduledConfigurationBackupRunStore;
use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

#[AsMessageHandler]
#[WithMonologChannel('scheduled_backup')]
final readonly class RunScheduledConfigurationBackupHandler
{
    /**
     * The recorder and the synchronizer are built at the first run that has a key: an encryption client built without a key would keep
     * that empty key until the worker restarts.
     *
     * @param Closure(): ConfigurationBackupRecorder $configurationBackupRecorderProvider
     * @param Closure(): BackupDestinationSynchronizer $backupDestinationSynchronizerProvider
     * @param Closure(): GeolocEncryptionKeyChecker $geolocEncryptionKeyCheckerProvider
     */
    public function __construct(
        #[AutowireServiceClosure(ConfigurationBackupRecorder::class)]
        private Closure $configurationBackupRecorderProvider,
        private ScheduledConfigurationBackupRunStore $scheduledConfigurationBackupRunStore,
        private ConfigurationBackupScheduleProvider $configurationBackupScheduleProvider,
        private BackupDestinationSynchronizationRequest $backupDestinationSynchronizationRequest,
        #[AutowireServiceClosure(BackupDestinationSynchronizer::class)]
        private Closure $backupDestinationSynchronizerProvider,
        #[AutowireServiceClosure(GeolocEncryptionKeyChecker::class)]
        private Closure $geolocEncryptionKeyCheckerProvider,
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
        try {
            ($this->geolocEncryptionKeyCheckerProvider)()->assertKeyIsValid();
        } catch (InvalidEncryptionKeyException $invalidEncryptionKeyException) {
            $this->logger->info(sprintf('Scheduled configuration backup skipped: %s', $invalidEncryptionKeyException->getMessage()));

            return;
        }

        // The worker keeps one EntityManager for every run: an object read by an earlier run would be exported with its old values.
        $this->entityManager->clear();

        $ranAt = $this->clock->now();
        $recordingResult = ($this->configurationBackupRecorderProvider)()->record(ConfigurationBackupReason::Scheduled);

        $this->storeRun($ranAt, $recordingResult->status);
        $this->logger->info($this->describeRecordingResult($recordingResult));

        // The send below replaces the one the recording asked for: left in place, the request would start a second send when the worker stops.
        $this->backupDestinationSynchronizationRequest->takeRequest();

        // Runs whatever the recording gave, so a destination that failed at an earlier run gets the backups it missed.
        ($this->backupDestinationSynchronizerProvider)()->synchronize(BackupDestinationSynchronizationTrigger::Scheduled);
    }

    private function storeRun(DateTimeImmutable $ranAt, ConfigurationBackupRecordingStatus $status): void
    {
        try {
            [$scheduleExpression, $nextRunAt] = $this->configurationBackupScheduleProvider->findNextRun($ranAt);

            $this->scheduledConfigurationBackupRunStore->save(new ScheduledConfigurationBackupRun($ranAt, $status, $nextRunAt, $scheduleExpression));
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Scheduled configuration backup: the result could not be stored: %s',
                ThrowableLogDescriber::describe($exception),
            ));
        }
    }

    private function describeRecordingResult(ConfigurationBackupRecordingResult $recordingResult): string
    {
        if (null === $recordingResult->backup) {
            return sprintf('Scheduled configuration backup ran: %s', $recordingResult->status->value);
        }

        return sprintf('Scheduled configuration backup ran: %s, backup "%s"', $recordingResult->status->value, $recordingResult->backup->id);
    }
}
