<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationSynchronizationOutcomeStatus;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Exception\BackupDestinationTimeBudgetSpentException;
use App\Exception\UnreadableConfigurationBackupException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationStatus;
use App\Model\BackupDestinationSynchronizationOutcome;
use App\Model\BackupDestinationTimeBudget;
use Closure;
use DateTimeImmutable;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Throwable;

/**
 * Copies the snapshots of GEOLOC_DATA_DIR/backups byte for byte to each backup destination, and deletes there the snapshots beyond the retention.
 * Keeps no state between runs: each run compares the local listing with the remote one.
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
        private BackupDestinationFilesystemAdapterFactoryInterface $backupDestinationFilesystemAdapterFactory,
        private BackupDestinationFailureClassifier $backupDestinationFailureClassifier,
        private BackupDestinationStatusStore $backupDestinationStatusStore,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: it runs after a response, after a command or in the scheduler, where an exception would stop the worker or fail the command.
     *
     * @return list<BackupDestinationSynchronizationOutcome> one per destination, in configuration order; none when the synchronization did not run
     */
    public function synchronize(BackupDestinationSynchronizationTrigger $trigger): array
    {
        $timeLimitBeforeTheRun = null;

        try {
            $destinations = ($this->configuredBackupDestinationsProvider)()->resolve();
            if ([] === $destinations) {
                return [];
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

            $outcomes = [];
            $synchronizationRan = $this->configurationBackupStore->runWhileSynchronizingDestinations(
                function () use ($destinations, $retentionCount, $timeBudget, &$outcomes): void {
                    $outcomes = $this->runPasses($destinations, $retentionCount, $timeBudget);
                },
                $trigger->waitsForTheLock(),
            );

            if (!$synchronizationRan) {
                $this->logger->info('Backup destinations: a synchronization is already running');

                return [];
            }

            return $outcomes;
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Backup destinations: the synchronization failed (%s)',
                $this->backupDestinationFailureClassifier->describeForLog($exception),
            ));

            return [];
        } finally {
            // The worker thread serves other requests and a command may go on after the run: they keep their own time limit.
            if (null !== $timeLimitBeforeTheRun) {
                set_time_limit($timeLimitBeforeTheRun);
            }
        }
    }

    /**
     * A snapshot written during a pass had its own synchronization skipped, since this one held the lock: the next pass sends it.
     * The local snapshots are listed once before the first pass and once after each pass: the listing made after a pass is the one the next pass sends.
     *
     * @param non-empty-list<BackupDestination> $destinations
     *
     * @return list<BackupDestinationSynchronizationOutcome> in configuration order
     */
    private function runPasses(array $destinations, int $retentionCount, BackupDestinationTimeBudget $timeBudget): array
    {
        $remoteDirectories = array_map(
            fn (BackupDestination $destination): BackupDestinationRemoteDirectory => new BackupDestinationRemoteDirectory($destination, $this->backupDestinationFilesystemAdapterFactory),
            $destinations,
        );
        $describedDestinations = array_map(static fn (BackupDestination $destination): string => $destination->describe(), $destinations);
        $statusesOfRun = $this->backupDestinationStatusStore->loadForRun($describedDestinations);

        $outcomesByDescribedDestination = [];
        $localBackupsById = $this->listLocalBackupsById();

        for ($passNumber = 1; $passNumber <= self::MAXIMUM_PASS_COUNT; ++$passNumber) {
            $attemptsOfThePass = $this->runOnePass($remoteDirectories, $statusesOfRun, $localBackupsById, $retentionCount, $timeBudget);

            $localBackupsByIdAfterThePass = $this->listLocalBackupsById();
            $backupWasRecordedDuringThePass = $this->holdsBackupNewerThanAllOf($localBackupsByIdAfterThePass, $localBackupsById);

            foreach ($attemptsOfThePass as $attempt) {
                $passOutcome = match ($attempt['outcome']->status) {
                    BackupDestinationSynchronizationOutcomeStatus::Succeeded => $this->saveSuccessUnlessBackupWasRecorded($attempt['outcome'], $attempt['attemptedAt'], $backupWasRecordedDuringThePass, $statusesOfRun),
                    BackupDestinationSynchronizationOutcomeStatus::Failed,
                    BackupDestinationSynchronizationOutcomeStatus::StoppedByTimeBudget,
                    BackupDestinationSynchronizationOutcomeStatus::MissedBackupRecordedDuringRun => $attempt['outcome'],
                };
                $describedDestination = $passOutcome->describedDestination;
                $outcomesByDescribedDestination[$describedDestination] = array_key_exists($describedDestination, $outcomesByDescribedDestination)
                    ? $outcomesByDescribedDestination[$describedDestination]->combineWithLaterPass($passOutcome)
                    : $passOutcome;
            }

            if (!$backupWasRecordedDuringThePass || $timeBudget->isSpentAt($this->clock->now())) {
                break;
            }

            $localBackupsById = $localBackupsByIdAfterThePass;
        }

        $outcomes = [];
        foreach ($describedDestinations as $describedDestination) {
            $outcome = $outcomesByDescribedDestination[$describedDestination];
            match ($outcome->status) {
                BackupDestinationSynchronizationOutcomeStatus::MissedBackupRecordedDuringRun => $this->logger->warning(sprintf(
                    'Backup destination "%s": a snapshot recorded during this run was not sent, the next run sends it',
                    $describedDestination,
                )),
                BackupDestinationSynchronizationOutcomeStatus::Succeeded,
                BackupDestinationSynchronizationOutcomeStatus::Failed,
                BackupDestinationSynchronizationOutcomeStatus::StoppedByTimeBudget => null,
            };

            $outcomes[] = $outcome;
        }

        return $outcomes;
    }

    /**
     * @param non-empty-list<BackupDestinationRemoteDirectory> $remoteDirectories
     * @param array<string, ConfigurationBackup> $localBackupsById
     *
     * @return list<array{outcome: BackupDestinationSynchronizationOutcome, attemptedAt: DateTimeImmutable}> one attempt per destination, in the order they ran
     */
    private function runOnePass(
        array $remoteDirectories,
        BackupDestinationStatusesOfRun $statusesOfRun,
        array $localBackupsById,
        int $retentionCount,
        BackupDestinationTimeBudget $timeBudget,
    ): array {
        $attempts = [];
        foreach ($this->orderLeastRecentlyAttemptedFirst($remoteDirectories, $statusesOfRun) as $remoteDirectory) {
            if ($timeBudget->isSpentAt($this->clock->now())) {
                $describedDestination = $remoteDirectory->destination->describe();
                $this->logTimeBudgetSpent($describedDestination, $timeBudget);
                $outcome = BackupDestinationSynchronizationOutcome::stoppedByTimeBudget($describedDestination, 0, 0);
            } else {
                $outcome = $this->synchronizeDestination($remoteDirectory, $statusesOfRun, $localBackupsById, $retentionCount, $timeBudget);
            }

            $attempts[] = ['outcome' => $outcome, 'attemptedAt' => $this->clock->now()];
        }

        return $attempts;
    }

    /**
     * Saves the status of a failed or stopped attempt at once. The status of a success is saved once the pass has ended.
     *
     * @param array<string, ConfigurationBackup> $localBackupsById
     */
    private function synchronizeDestination(
        BackupDestinationRemoteDirectory $remoteDirectory,
        BackupDestinationStatusesOfRun $statusesOfRun,
        array $localBackupsById,
        int $retentionCount,
        BackupDestinationTimeBudget $timeBudget,
    ): BackupDestinationSynchronizationOutcome {
        $describedDestination = $remoteDirectory->destination->describe();
        $previousStatus = $statusesOfRun->find($describedDestination) ?? BackupDestinationStatus::neverAttempted();
        $sentFileSizesByName = [];
        $deletedFileNames = [];
        $firstFailure = null;

        try {
            $this->assertTimeBudgetLeft($timeBudget);
            $remoteFileSizesByName = $remoteDirectory->listFileSizesByName();
            $remoteBackupIds = $this->listRemoteBackupIds($remoteFileSizesByName);
            $targetBackupIds = $this->computeTargetBackupIds($remoteBackupIds, array_keys($localBackupsById), $retentionCount);

            foreach ($targetBackupIds as $targetBackupId) {
                $localBackup = $localBackupsById[$targetBackupId] ?? null;
                $targetFileName = $this->configurationBackupStore->buildBackupFileName($targetBackupId);
                if (null === $localBackup || BackupDestinationRemoteDirectory::isListedWithSize($remoteFileSizesByName, $targetFileName, $localBackup->sizeInBytes)) {
                    continue;
                }

                $this->assertTimeBudgetLeft($timeBudget);

                try {
                    $encryptedContents = $this->readLocalEncryptedContents($targetBackupId);
                    if (null !== $encryptedContents) {
                        $remoteDirectory->writeFile($targetFileName, $encryptedContents);
                        $sentFileSizesByName[$targetFileName] = strlen($encryptedContents);
                    }
                } catch (Throwable $exception) {
                    if ($this->backupDestinationFailureClassifier->classify($exception)->concernsTheWholeDestination()) {
                        throw $exception;
                    }

                    // One snapshot that cannot be read or written keeps neither the other ones from being sent nor the rotation from running.
                    $firstFailure ??= $exception;
                }
            }

            foreach ($remoteBackupIds as $remoteBackupId) {
                if (in_array($remoteBackupId, $targetBackupIds, true)) {
                    continue;
                }

                $this->assertTimeBudgetLeft($timeBudget);
                $deletedFileName = $this->configurationBackupStore->buildBackupFileName($remoteBackupId);
                $remoteDirectory->deleteFile($deletedFileName);
                $deletedFileNames[] = $deletedFileName;
            }

            if ([] !== $sentFileSizesByName || [] !== $deletedFileNames) {
                $this->assertTimeBudgetLeft($timeBudget);
                $remoteDirectory->confirmOperationsByListing($sentFileSizesByName, $deletedFileNames);
            }
        } catch (BackupDestinationTimeBudgetSpentException $exception) {
            $this->logTimeBudgetSpent($describedDestination, $exception->timeBudget);

            if (null === $firstFailure) {
                $this->saveStatus($statusesOfRun, $describedDestination, $previousStatus->withInterruptedAttempt($this->clock->now()));

                return BackupDestinationSynchronizationOutcome::stoppedByTimeBudget($describedDestination, count($sentFileSizesByName), count($deletedFileNames));
            }
        } catch (Throwable $exception) {
            $firstFailure ??= $exception;
        }

        if (null !== $firstFailure) {
            $failure = $this->backupDestinationFailureClassifier->classify($firstFailure);
            $this->logger->error(sprintf(
                'Backup destination "%s" failed: %s (%s)',
                $describedDestination,
                $failure->value,
                $this->backupDestinationFailureClassifier->describeForLog($firstFailure),
            ));
            $this->saveStatus($statusesOfRun, $describedDestination, $previousStatus->withFailure($this->clock->now(), $failure));

            return BackupDestinationSynchronizationOutcome::failed($describedDestination, count($sentFileSizesByName), count($deletedFileNames), $failure);
        }

        $this->logger->info(sprintf(
            'Backup destination "%s": %d snapshots sent, %d deleted by remote rotation',
            $describedDestination,
            count($sentFileSizesByName),
            count($deletedFileNames),
        ));

        return BackupDestinationSynchronizationOutcome::succeeded($describedDestination, count($sentFileSizesByName), count($deletedFileNames));
    }

    /**
     * A destination that holds every snapshot listed before the pass is a success only when no snapshot was recorded during the pass:
     * a success would cover a snapshot that the destination does not hold.
     */
    private function saveSuccessUnlessBackupWasRecorded(
        BackupDestinationSynchronizationOutcome $succeededPassOutcome,
        DateTimeImmutable $attemptedAt,
        bool $backupWasRecordedDuringThePass,
        BackupDestinationStatusesOfRun $statusesOfRun,
    ): BackupDestinationSynchronizationOutcome {
        $describedDestination = $succeededPassOutcome->describedDestination;
        $previousStatus = $statusesOfRun->find($describedDestination) ?? BackupDestinationStatus::neverAttempted();

        if ($backupWasRecordedDuringThePass) {
            $this->saveStatus($statusesOfRun, $describedDestination, $previousStatus->withInterruptedAttempt($attemptedAt));

            return BackupDestinationSynchronizationOutcome::missedBackupRecordedDuringRun(
                $describedDestination,
                $succeededPassOutcome->sentCount,
                $succeededPassOutcome->deletedCount,
            );
        }

        $this->saveStatus($statusesOfRun, $describedDestination, $previousStatus->withSuccess($attemptedAt));

        return $succeededPassOutcome;
    }

    /**
     * @param array<string, ?int> $remoteFileSizesByName
     *
     * @return list<string> ids of the remote files named like a snapshot
     */
    private function listRemoteBackupIds(array $remoteFileSizesByName): array
    {
        $remoteBackupIds = [];
        foreach (array_keys($remoteFileSizesByName) as $remoteFileName) {
            // PHP turns a file name made of digits only into an integer key.
            $remoteBackupId = $this->configurationBackupStore->parseBackupFileName((string) $remoteFileName);
            if (null !== $remoteBackupId) {
                $remoteBackupIds[] = $remoteBackupId;
            }
        }

        return $remoteBackupIds;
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
     * The newest snapshots among the local and the remote ones: after the loss of the data volume, the remote copies stay until newer snapshots replace them,
     * and a snapshot deleted by hand on the server is neither sent again nor deleted remotely before newer ones push it out.
     *
     * @param list<string> $remoteBackupIds
     * @param list<string> $localBackupIds
     *
     * @return list<string> newest first
     */
    private function computeTargetBackupIds(array $remoteBackupIds, array $localBackupIds, int $retentionCount): array
    {
        $knownBackupIds = array_values(array_unique([...$remoteBackupIds, ...$localBackupIds]));

        // The id starts with a fixed-width UTC timestamp, so the id order is the creation order.
        usort($knownBackupIds, static fn (string $firstBackupId, string $secondBackupId): int => strcmp($secondBackupId, $firstBackupId));

        return array_slice($knownBackupIds, 0, $retentionCount);
    }

    /**
     * Returns null when the snapshot was deleted since the listing, by the local rotation or by hand.
     *
     * @throws UnreadableConfigurationBackupException when the snapshot exists but cannot be read
     */
    private function readLocalEncryptedContents(string $backupId): ?string
    {
        try {
            return $this->configurationBackupStore->readEncryptedContents($backupId);
        } catch (UnreadableConfigurationBackupException $exception) {
            if ($exception->backupWasNotFound) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Never attempted first, then the least recently attempted: a slow destination that spent the time budget runs after the others next time.
     *
     * @param non-empty-list<BackupDestinationRemoteDirectory> $remoteDirectories
     *
     * @return non-empty-list<BackupDestinationRemoteDirectory>
     */
    private function orderLeastRecentlyAttemptedFirst(array $remoteDirectories, BackupDestinationStatusesOfRun $statusesOfRun): array
    {
        $orderedRemoteDirectories = $remoteDirectories;

        // usort() keeps the configuration order between destinations with the same last attempt.
        usort(
            $orderedRemoteDirectories,
            static function (BackupDestinationRemoteDirectory $firstRemoteDirectory, BackupDestinationRemoteDirectory $secondRemoteDirectory) use ($statusesOfRun): int {
                $firstLastAttemptedAt = $statusesOfRun->find($firstRemoteDirectory->destination->describe())?->lastAttemptedAt;
                $secondLastAttemptedAt = $statusesOfRun->find($secondRemoteDirectory->destination->describe())?->lastAttemptedAt;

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

        return $orderedRemoteDirectories;
    }

    private function saveStatus(BackupDestinationStatusesOfRun $statusesOfRun, string $describedDestination, BackupDestinationStatus $status): void
    {
        try {
            $statusesOfRun->saveOne($describedDestination, $status);
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Backup destination "%s": the send result could not be saved (%s)',
                $describedDestination,
                $this->backupDestinationFailureClassifier->describeForLog($exception),
            ));
        }
    }

    /**
     * @throws BackupDestinationTimeBudgetSpentException
     */
    private function assertTimeBudgetLeft(BackupDestinationTimeBudget $timeBudget): void
    {
        if ($timeBudget->isSpentAt($this->clock->now())) {
            throw new BackupDestinationTimeBudgetSpentException($timeBudget);
        }
    }

    private function logTimeBudgetSpent(string $describedDestination, BackupDestinationTimeBudget $timeBudget): void
    {
        $this->logger->warning(sprintf(
            'Backup destination "%s": time budget of %d s spent, the next run continues',
            $describedDestination,
            $timeBudget->seconds,
        ));
    }
}
