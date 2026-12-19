<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationSynchronizationStatus;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\BackupDestinationType;
use App\Exception\InvalidBackupDestinationException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationSynchronizationResult;
use App\Model\BackupDestinationSynchronizationRunResult;
use App\Model\BackupDestinationTimeBudget;
use App\Model\ConfigurationBackup;
use App\Security\ThrowableLogDescriber;
use Closure;
use DateTimeImmutable;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Throwable;

/**
 * Runs, for each configured backup destination, the synchronizer of its type, in up to three passes: a backup recorded during a pass is sent by the next one.
 * Keeps no state between runs: the synchronizers compare the local listing with the remote one, or with the id of the last backup sent to each e-mail recipient.
 */
#[WithMonologChannel('backup_destination')]
final readonly class BackupDestinationSynchronizer
{
    private const int MAXIMUM_PASS_COUNT = 3;

    // The budget, one operation of up to 8 s started just before it ends, and a private key protected by a passphrase, which phpseclib takes up to 17 s to decrypt.
    private const int TIME_LIMIT_OF_A_RUN_WITH_A_BUDGET_IN_SECONDS = 60;

    /**
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     */
    public function __construct(
        #[AutowireServiceClosure(ConfiguredBackupDestinations::class)]
        private Closure $configuredBackupDestinationsProvider,
        private ConfigurationBackupStore $configurationBackupStore,
        private ConfigurationBackupRetentionCount $configurationBackupRetentionCount,
        private BackupDestinationStatusStore $backupDestinationStatusStore,
        private BackupDestinationRemoteDirectorySynchronizer $backupDestinationRemoteDirectorySynchronizer,
        private BackupDestinationEmailSynchronizer $backupDestinationEmailSynchronizer,
        private BackupDestinationAttemptRecorder $backupDestinationAttemptRecorder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: it runs after a response, after a command or in the scheduler, where an exception would stop the worker or fail the command.
     */
    public function synchronize(BackupDestinationSynchronizationTrigger $trigger): BackupDestinationSynchronizationRunResult
    {
        $timeLimitBeforeTheRun = null;

        try {
            try {
                $destinations = ($this->configuredBackupDestinationsProvider)()->resolve();
            } catch (InvalidBackupDestinationException $exception) {
                $this->logSynchronizationFailed($exception);

                return BackupDestinationSynchronizationRunResult::invalidConfiguration($exception->getMessage());
            }

            if ([] === $destinations) {
                return BackupDestinationSynchronizationRunResult::noDestination();
            }

            $retentionCount = $this->configurationBackupRetentionCount->resolve();

            $timeBudget = BackupDestinationTimeBudget::unlimited();
            $timeBudgetInSeconds = $trigger->getTimeBudgetInSeconds();
            if (null !== $timeBudgetInSeconds) {
                $timeLimitBeforeTheRun = (int) ini_get('max_execution_time');
                // In the FrankenPHP worker, the time limit of the request goes on after the response: set_time_limit() restarts it.
                set_time_limit(self::TIME_LIMIT_OF_A_RUN_WITH_A_BUDGET_IN_SECONDS);
                $timeBudget = BackupDestinationTimeBudget::startingAt($this->clock->now(), $timeBudgetInSeconds);
            }

            $synchronizationResults = [];
            $synchronizationRan = $this->configurationBackupStore->runWhileSynchronizingDestinations(
                function () use ($destinations, $retentionCount, $timeBudget, &$synchronizationResults): void {
                    $synchronizationResults = $this->runPasses($destinations, $retentionCount, $timeBudget);
                },
                $trigger->waitsForTheLock(),
            );

            if (!$synchronizationRan) {
                $this->logger->info('Backup destinations: a synchronization is already running');

                return BackupDestinationSynchronizationRunResult::alreadyRunning();
            }

            return BackupDestinationSynchronizationRunResult::ran($synchronizationResults);
        } catch (Throwable $exception) {
            $this->logSynchronizationFailed($exception);

            return BackupDestinationSynchronizationRunResult::failed();
        } finally {
            // The worker thread serves other requests and a command may go on after the run: they keep their own time limit.
            if (null !== $timeLimitBeforeTheRun) {
                set_time_limit($timeLimitBeforeTheRun);
            }
        }
    }

    private function logSynchronizationFailed(Throwable $exception): void
    {
        $this->logger->error(sprintf(
            'Backup destinations: the synchronization failed (%s)',
            ThrowableLogDescriber::describe($exception),
        ));
    }

    /**
     * A backup written during a pass had its own synchronization skipped, since this one held the lock: the next pass sends it.
     * The local backups are listed once before the first pass and once after each pass: the listing made after a pass is the one the next pass sends.
     *
     * @param non-empty-list<BackupDestination> $destinations
     *
     * @return list<BackupDestinationSynchronizationResult> in configuration order
     */
    private function runPasses(array $destinations, int $retentionCount, BackupDestinationTimeBudget $timeBudget): array
    {
        $describedDestinations = array_map(static fn (BackupDestination $destination): string => $destination->describe(), $destinations);
        $run = new BackupDestinationSynchronizationRun($this->backupDestinationStatusStore->loadForRun($destinations), $retentionCount, $timeBudget);

        $resultsByDescribedDestination = [];
        $localBackupsById = $this->listLocalBackupsById();

        for ($passNumber = 1; $passNumber <= self::MAXIMUM_PASS_COUNT; ++$passNumber) {
            $attemptsOfThePass = $this->runOnePass($destinations, $run, $localBackupsById);

            $localBackupsByIdAfterThePass = $this->listLocalBackupsById();
            $backupWasRecordedDuringThePass = $this->holdsBackupNewerThanAllOf($localBackupsByIdAfterThePass, $localBackupsById);

            foreach ($attemptsOfThePass as $attempt) {
                $passResult = match ($attempt['synchronizationResult']->status) {
                    BackupDestinationSynchronizationStatus::Succeeded => $this->backupDestinationAttemptRecorder->recordSuccessUnlessBackupWasRecorded($attempt['synchronizationResult'], $attempt['attemptedAt'], $backupWasRecordedDuringThePass, $run->statusesOfRun),
                    BackupDestinationSynchronizationStatus::Failed,
                    BackupDestinationSynchronizationStatus::StoppedByTimeBudget,
                    BackupDestinationSynchronizationStatus::MissedBackupRecordedDuringRun => $attempt['synchronizationResult'],
                };
                $describedDestination = $passResult->describedDestination;
                $resultsByDescribedDestination[$describedDestination] = array_key_exists($describedDestination, $resultsByDescribedDestination)
                    ? $resultsByDescribedDestination[$describedDestination]->combineWithLaterPass($passResult)
                    : $passResult;
            }

            if (!$backupWasRecordedDuringThePass || $timeBudget->isSpentAt($this->clock->now())) {
                break;
            }

            $localBackupsById = $localBackupsByIdAfterThePass;
        }

        $synchronizationResults = [];
        foreach ($describedDestinations as $describedDestination) {
            $synchronizationResult = $resultsByDescribedDestination[$describedDestination];
            match ($synchronizationResult->status) {
                BackupDestinationSynchronizationStatus::MissedBackupRecordedDuringRun => $this->logger->warning(sprintf(
                    'Backup destination "%s": a backup recorded during this run was not sent, the next run sends it',
                    $describedDestination,
                )),
                BackupDestinationSynchronizationStatus::Succeeded,
                BackupDestinationSynchronizationStatus::Failed,
                BackupDestinationSynchronizationStatus::StoppedByTimeBudget => null,
            };

            $synchronizationResults[] = $synchronizationResult;
        }

        return $synchronizationResults;
    }

    /**
     * @param non-empty-list<BackupDestination> $destinations
     * @param array<string, ConfigurationBackup> $localBackupsById newest first
     *
     * @return list<array{synchronizationResult: BackupDestinationSynchronizationResult, attemptedAt: DateTimeImmutable}> one attempt per destination, in the order they ran
     */
    private function runOnePass(array $destinations, BackupDestinationSynchronizationRun $run, array $localBackupsById): array
    {
        $attempts = [];
        foreach ($this->orderLeastRecentlyAttemptedFirst($destinations, $run->statusesOfRun) as $destination) {
            if ($run->timeBudget->isSpentAt($this->clock->now())) {
                $describedDestination = $destination->describe();
                $this->backupDestinationAttemptRecorder->logTimeBudgetSpent($describedDestination, $run->timeBudget);
                $synchronizationResult = BackupDestinationSynchronizationResult::stoppedByTimeBudget($describedDestination, 0, 0);
            } else {
                $synchronizationResult = $this->findTypeSynchronizer($destination->type)->synchronizeDuringPass($destination, $run, $localBackupsById);
            }

            $attempts[] = ['synchronizationResult' => $synchronizationResult, 'attemptedAt' => $this->clock->now()];
        }

        return $attempts;
    }

    private function findTypeSynchronizer(BackupDestinationType $type): BackupDestinationTypeSynchronizerInterface
    {
        return match ($type) {
            BackupDestinationType::Sftp,
            BackupDestinationType::S3 => $this->backupDestinationRemoteDirectorySynchronizer,
            BackupDestinationType::Email => $this->backupDestinationEmailSynchronizer,
        };
    }

    /**
     * @return array<string, ConfigurationBackup> newest first
     */
    private function listLocalBackupsById(): array
    {
        $localBackupsById = [];
        foreach ($this->configurationBackupStore->list() as $localBackup) {
            $localBackupsById[$localBackup->id] = $localBackup;
        }

        return $localBackupsById;
    }

    /**
     * @param array<string, ConfigurationBackup> $laterLocalBackupsById newest first
     * @param array<string, ConfigurationBackup> $earlierLocalBackupsById newest first
     */
    private function holdsBackupNewerThanAllOf(array $laterLocalBackupsById, array $earlierLocalBackupsById): bool
    {
        $newestLaterBackupId = array_key_first($laterLocalBackupsById);
        if (null === $newestLaterBackupId) {
            return false;
        }

        $newestEarlierBackupId = array_key_first($earlierLocalBackupsById);

        // The id starts with a fixed-width UTC timestamp, so the id order is the creation order.
        return null === $newestEarlierBackupId || strcmp($newestLaterBackupId, $newestEarlierBackupId) > 0;
    }

    /**
     * Never attempted first, then the least recently attempted: a slow destination that spent the time budget runs after the others next time.
     *
     * @param non-empty-list<BackupDestination> $destinations
     *
     * @return non-empty-list<BackupDestination>
     */
    private function orderLeastRecentlyAttemptedFirst(array $destinations, BackupDestinationStatusesOfRun $statusesOfRun): array
    {
        $orderedDestinations = $destinations;

        // usort() keeps the configuration order between destinations with the same last attempt.
        usort(
            $orderedDestinations,
            static function (BackupDestination $firstDestination, BackupDestination $secondDestination) use ($statusesOfRun): int {
                $firstLastAttemptedAt = $statusesOfRun->find($firstDestination->describe())?->lastAttemptedAt;
                $secondLastAttemptedAt = $statusesOfRun->find($secondDestination->describe())?->lastAttemptedAt;

                if (null === $firstLastAttemptedAt && null === $secondLastAttemptedAt) {
                    return 0;
                }

                if (null === $firstLastAttemptedAt) {
                    return -1;
                }

                if (null === $secondLastAttemptedAt) {
                    return 1;
                }

                return $firstLastAttemptedAt <=> $secondLastAttemptedAt;
            },
        );

        return $orderedDestinations;
    }
}
