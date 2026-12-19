<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationFailureScope;
use App\Enum\BackupDestinationSynchronizationStatus;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\BackupDestinationType;
use App\Exception\BackupDestinationTimeBudgetSpentException;
use App\Exception\UnreadableConfigurationBackupException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationStatus;
use App\Model\BackupDestinationSynchronizationResult;
use App\Model\BackupDestinationTimeBudget;
use App\Model\ConfigurationBackup;
use App\Model\EmailRecipientDeliveryStatus;
use App\Security\ThrowableLogDescriber;
use Closure;
use DateTimeImmutable;
use LogicException;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Throwable;

/**
 * Copies the backups of GEOLOC_DATA_DIR/backups byte for byte to each SFTP or S3 destination, and deletes there the backups beyond the retention.
 * Sends each new backup to an e-mail destination, one e-mail per backup and per recipient, with no rotation.
 * Keeps no state between runs, except the id of the last backup sent by e-mail to each recipient, kept in the status file: an SFTP or S3 run compares the local listing with the remote one.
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
        private BackupEmailRecipientLoop $backupEmailRecipientLoop,
        private BackupDestinationStatusStore $backupDestinationStatusStore,
        private BackupEmailSender $backupEmailSender,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: it runs after a response, after a command or in the scheduler, where an exception would stop the worker or fail the command.
     *
     * @return list<BackupDestinationSynchronizationResult> one per destination, in configuration order; none when the synchronization did not run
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

            $synchronizationResults = [];
            $synchronizationRan = $this->configurationBackupStore->runWhileSynchronizingDestinations(
                function () use ($destinations, $retentionCount, $timeBudget, &$synchronizationResults): void {
                    $synchronizationResults = $this->runPasses($destinations, $retentionCount, $timeBudget);
                },
                $trigger->waitsForTheLock(),
            );

            if (!$synchronizationRan) {
                $this->logger->info('Backup destinations: a synchronization is already running');

                return [];
            }

            return $synchronizationResults;
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Backup destinations: the synchronization failed (%s)',
                ThrowableLogDescriber::describe($exception),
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
     * A backup written during a pass had its own synchronization skipped, since this one held the lock: the next pass sends it.
     * The local backups are listed once before the first pass and once after each pass: the listing made after a pass is the one the next pass sends.
     *
     * @param non-empty-list<BackupDestination> $destinations
     *
     * @return list<BackupDestinationSynchronizationResult> in configuration order
     */
    private function runPasses(array $destinations, int $retentionCount, BackupDestinationTimeBudget $timeBudget): array
    {
        $remoteDirectoriesByDescribedDestination = $this->createRemoteDirectoriesByDescribedDestination($destinations);
        $describedDestinations = array_map(static fn (BackupDestination $destination): string => $destination->describe(), $destinations);
        $statusesOfRun = $this->backupDestinationStatusStore->loadForRun($destinations);

        $resultsByDescribedDestination = [];
        $localBackupsById = $this->listLocalBackupsById();

        for ($passNumber = 1; $passNumber <= self::MAXIMUM_PASS_COUNT; ++$passNumber) {
            $attemptsOfThePass = $this->runOnePass($destinations, $remoteDirectoriesByDescribedDestination, $statusesOfRun, $localBackupsById, $retentionCount, $timeBudget);

            $localBackupsByIdAfterThePass = $this->listLocalBackupsById();
            $backupWasRecordedDuringThePass = $this->holdsBackupNewerThanAllOf($localBackupsByIdAfterThePass, $localBackupsById);

            foreach ($attemptsOfThePass as $attempt) {
                $passResult = match ($attempt['synchronizationResult']->status) {
                    BackupDestinationSynchronizationStatus::Succeeded => $this->saveSuccessUnlessBackupWasRecorded($attempt['synchronizationResult'], $attempt['attemptedAt'], $backupWasRecordedDuringThePass, $statusesOfRun),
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
     * An e-mail destination has no remote directory.
     *
     * @param non-empty-list<BackupDestination> $destinations
     *
     * @return array<string, BackupDestinationRemoteDirectory>
     */
    private function createRemoteDirectoriesByDescribedDestination(array $destinations): array
    {
        $remoteDirectoriesByDescribedDestination = [];
        foreach ($destinations as $destination) {
            $remoteDirectoriesByDescribedDestination[$destination->describe()] = match ($destination->type) {
                BackupDestinationType::Sftp,
                BackupDestinationType::S3 => new BackupDestinationRemoteDirectory($destination, $this->backupDestinationFilesystemAdapterFactory),
                BackupDestinationType::Email => null,
            };
        }

        return array_filter($remoteDirectoriesByDescribedDestination);
    }

    /**
     * @param non-empty-list<BackupDestination> $destinations
     * @param array<string, BackupDestinationRemoteDirectory> $remoteDirectoriesByDescribedDestination
     * @param array<string, ConfigurationBackup> $localBackupsById
     *
     * @return list<array{synchronizationResult: BackupDestinationSynchronizationResult, attemptedAt: DateTimeImmutable}> one attempt per destination, in the order they ran
     */
    private function runOnePass(
        array $destinations,
        array $remoteDirectoriesByDescribedDestination,
        BackupDestinationStatusesOfRun $statusesOfRun,
        array $localBackupsById,
        int $retentionCount,
        BackupDestinationTimeBudget $timeBudget,
    ): array {
        $attempts = [];
        foreach ($this->orderLeastRecentlyAttemptedFirst($destinations, $statusesOfRun) as $destination) {
            if ($timeBudget->isSpentAt($this->clock->now())) {
                $describedDestination = $destination->describe();
                $this->logTimeBudgetSpent($describedDestination, $timeBudget);
                $synchronizationResult = BackupDestinationSynchronizationResult::stoppedByTimeBudget($describedDestination, 0, 0);
            } else {
                $synchronizationResult = $this->synchronizeDestination($destination, $remoteDirectoriesByDescribedDestination, $statusesOfRun, $localBackupsById, $retentionCount, $timeBudget);
            }

            $attempts[] = ['synchronizationResult' => $synchronizationResult, 'attemptedAt' => $this->clock->now()];
        }

        return $attempts;
    }

    /**
     * Saves the status of a failed or stopped attempt at once. The status of a success is saved once the pass has ended.
     *
     * @param array<string, BackupDestinationRemoteDirectory> $remoteDirectoriesByDescribedDestination
     * @param array<string, ConfigurationBackup> $localBackupsById
     */
    private function synchronizeDestination(
        BackupDestination $destination,
        array $remoteDirectoriesByDescribedDestination,
        BackupDestinationStatusesOfRun $statusesOfRun,
        array $localBackupsById,
        int $retentionCount,
        BackupDestinationTimeBudget $timeBudget,
    ): BackupDestinationSynchronizationResult {
        return match ($destination->type) {
            BackupDestinationType::Sftp,
            BackupDestinationType::S3 => $this->synchronizeRemoteDirectory(
                $remoteDirectoriesByDescribedDestination[$destination->describe()] ?? throw new LogicException('An SFTP or S3 destination has a remote directory.'),
                $statusesOfRun,
                $localBackupsById,
                $retentionCount,
                $timeBudget,
            ),
            BackupDestinationType::Email => $this->sendNewBackupsByEmail($destination, $statusesOfRun, $localBackupsById, $timeBudget),
        };
    }

    /**
     * @param array<string, ConfigurationBackup> $localBackupsById
     */
    private function synchronizeRemoteDirectory(
        BackupDestinationRemoteDirectory $remoteDirectory,
        BackupDestinationStatusesOfRun $statusesOfRun,
        array $localBackupsById,
        int $retentionCount,
        BackupDestinationTimeBudget $timeBudget,
    ): BackupDestinationSynchronizationResult {
        $describedDestination = $remoteDirectory->destination->describe();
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
                    // One backup that cannot be read or written keeps neither the other ones from being sent nor the rotation from running.
                    match ($this->backupDestinationFailureClassifier->classify($exception)->scope()) {
                        BackupDestinationFailureScope::Backup => $firstFailure ??= $exception,
                        BackupDestinationFailureScope::Recipient,
                        BackupDestinationFailureScope::Destination => throw $exception,
                    };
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
                return $this->recordStoppedByTimeBudget($describedDestination, $statusesOfRun, count($sentFileSizesByName), count($deletedFileNames));
            }
        } catch (Throwable $exception) {
            $firstFailure ??= $exception;
        }

        if (null !== $firstFailure) {
            return $this->recordFailure($describedDestination, $statusesOfRun, $firstFailure, count($sentFileSizesByName), count($deletedFileNames));
        }

        $this->logger->info(sprintf(
            'Backup destination "%s": %d backups sent, %d deleted by remote rotation',
            $describedDestination,
            count($sentFileSizesByName),
            count($deletedFileNames),
        ));

        return BackupDestinationSynchronizationResult::succeeded($describedDestination, count($sentFileSizesByName), count($deletedFileNames));
    }

    /**
     * Sends, one e-mail per recipient, the backups each recipient has not received yet, and saves the id of each one at once:
     * a stop or a crash after a delivery never sends the same e-mail twice. A recipient with no id saved yet receives the newest backup only,
     * or every backup from the first one the sending server refused it.
     * The recipients are served from the least behind to the most behind, each one oldest first: a corrected address catching up on what it missed
     * cannot spend the time budget before the others receive the newest backup.
     * A backup rotated away since the listing is no longer sent.
     * A refusal of one recipient by the sending server stops that recipient for the run, not the others, and fails the destination at the end of the run.
     * Any other failure stops the destination at once, so the saved ids only move over a contiguous run of backups.
     *
     * @param array<string, ConfigurationBackup> $localBackupsById newest first
     */
    private function sendNewBackupsByEmail(
        BackupDestination $destination,
        BackupDestinationStatusesOfRun $statusesOfRun,
        array $localBackupsById,
        BackupDestinationTimeBudget $timeBudget,
    ): BackupDestinationSynchronizationResult {
        $describedDestination = $destination->describe();
        $newestBackupId = (string) array_key_first($localBackupsById);
        $localBackupsOldestFirst = array_reverse($localBackupsById);
        $encryptedContentsByBackupId = [];
        $firstRefusal = null;
        $backupBeingSentId = '';
        $sentCount = 0;

        try {
            $this->backupEmailRecipientLoop->sendToEachRecipient(
                $this->orderRecipientAddressesLeastBehindFirst($destination, $statusesOfRun),
                function (string $recipientAddress) use ($destination, $statusesOfRun, $describedDestination, $newestBackupId, $localBackupsOldestFirst, $timeBudget, &$encryptedContentsByBackupId, &$backupBeingSentId, &$sentCount): void {
                    foreach ($localBackupsOldestFirst as $backupToSend) {
                        $recipientStatus = $this->findRecipientStatus($statusesOfRun, $describedDestination, $recipientAddress);
                        if (!$recipientStatus->isDueBackup($backupToSend->id, $newestBackupId)) {
                            continue;
                        }

                        $this->assertTimeBudgetLeft($timeBudget);

                        if (!array_key_exists($backupToSend->id, $encryptedContentsByBackupId)) {
                            $encryptedContentsByBackupId[$backupToSend->id] = $this->readLocalEncryptedContents($backupToSend->id);
                        }
                        $encryptedContents = $encryptedContentsByBackupId[$backupToSend->id];
                        if (null === $encryptedContents) {
                            continue;
                        }

                        $backupBeingSentId = $backupToSend->id;
                        $this->backupEmailSender->sendBackup($destination, $recipientAddress, $backupToSend, $encryptedContents, $timeBudget);

                        ++$sentCount;

                        $this->saveRecipientStatus($statusesOfRun, $describedDestination, $recipientAddress, $recipientStatus->withDeliveredBackup($backupToSend->id));
                    }
                },
                function (string $recipientAddress, Throwable $refusal, BackupDestinationFailure $failure) use ($statusesOfRun, $describedDestination, &$backupBeingSentId, &$firstRefusal): void {
                    $this->logger->error(sprintf(
                        'Backup destination "%s": %s',
                        $describedDestination,
                        BackupEmailRecipientLoop::describeRecipientRefusalForLog($recipientAddress, $failure, $refusal),
                    ));

                    $recipientStatus = $this->findRecipientStatus($statusesOfRun, $describedDestination, $recipientAddress);
                    $this->saveRecipientStatus($statusesOfRun, $describedDestination, $recipientAddress, $recipientStatus->withRefusal($this->clock->now(), $backupBeingSentId));
                    $firstRefusal ??= $refusal;
                },
            );
        } catch (BackupDestinationTimeBudgetSpentException $exception) {
            $this->logTimeBudgetSpent($describedDestination, $exception->timeBudget);

            if (null === $firstRefusal) {
                return $this->recordStoppedByTimeBudget($describedDestination, $statusesOfRun, $sentCount, 0);
            }
        } catch (Throwable $exception) {
            return $this->recordFailure($describedDestination, $statusesOfRun, $exception, $sentCount, 0);
        }

        if (null !== $firstRefusal) {
            return $this->recordFailure($describedDestination, $statusesOfRun, $firstRefusal, $sentCount, 0);
        }

        $this->logger->info(sprintf('Backup destination "%s": %d e-mails sent', $describedDestination, $sentCount));

        return BackupDestinationSynchronizationResult::succeeded($describedDestination, $sentCount, 0);
    }

    /**
     * usort() keeps the configuration order between recipients equally behind.
     *
     * @return list<string>
     */
    private function orderRecipientAddressesLeastBehindFirst(BackupDestination $destination, BackupDestinationStatusesOfRun $statusesOfRun): array
    {
        $describedDestination = $destination->describe();
        $orderedRecipientAddresses = $destination->getEmailRecipientAddresses();

        usort(
            $orderedRecipientAddresses,
            function (string $firstRecipientAddress, string $secondRecipientAddress) use ($statusesOfRun, $describedDestination): int {
                $firstRecipientStatus = $this->findRecipientStatus($statusesOfRun, $describedDestination, $firstRecipientAddress);
                $secondRecipientStatus = $this->findRecipientStatus($statusesOfRun, $describedDestination, $secondRecipientAddress);

                return $secondRecipientStatus->compareStart($firstRecipientStatus);
            },
        );

        return $orderedRecipientAddresses;
    }

    private function findRecipientStatus(BackupDestinationStatusesOfRun $statusesOfRun, string $describedDestination, string $recipientAddress): EmailRecipientDeliveryStatus
    {
        $destinationStatus = $statusesOfRun->find($describedDestination);

        return $destinationStatus?->findRecipientStatus($recipientAddress) ?? EmailRecipientDeliveryStatus::neverSent();
    }

    private function saveRecipientStatus(
        BackupDestinationStatusesOfRun $statusesOfRun,
        string $describedDestination,
        string $recipientAddress,
        EmailRecipientDeliveryStatus $recipientStatus,
    ): void {
        $destinationStatus = $statusesOfRun->find($describedDestination) ?? BackupDestinationStatus::neverAttempted();

        $this->saveStatus($statusesOfRun, $describedDestination, $destinationStatus->withRecipientStatus($recipientAddress, $recipientStatus));
    }

    /**
     * Reads the status at this moment: an e-mail destination has saved the id of each backup it sent since the run started.
     */
    private function recordStoppedByTimeBudget(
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
    private function recordFailure(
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
    private function saveSuccessUnlessBackupWasRecorded(
        BackupDestinationSynchronizationResult $succeededPassResult,
        DateTimeImmutable $attemptedAt,
        bool $backupWasRecordedDuringThePass,
        BackupDestinationStatusesOfRun $statusesOfRun,
    ): BackupDestinationSynchronizationResult {
        $describedDestination = $succeededPassResult->describedDestination;
        $previousStatus = $statusesOfRun->find($describedDestination) ?? BackupDestinationStatus::neverAttempted();

        if ($backupWasRecordedDuringThePass) {
            $this->saveStatus($statusesOfRun, $describedDestination, $previousStatus->withInterruptedAttempt($attemptedAt));

            return BackupDestinationSynchronizationResult::missedBackupRecordedDuringRun(
                $describedDestination,
                $succeededPassResult->sentCount,
                $succeededPassResult->deletedCount,
            );
        }

        $this->saveStatus($statusesOfRun, $describedDestination, $previousStatus->withSuccess($attemptedAt));

        return $succeededPassResult;
    }

    /**
     * @param array<string, ?int> $remoteFileSizesByName
     *
     * @return list<string> ids of the remote files named like a backup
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
     * The newest backups among the local and the remote ones: after the loss of the data volume, the remote copies stay until newer backups replace them,
     * and a backup deleted by hand on the server is neither sent again nor deleted remotely before newer ones push it out.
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
     * Returns null when the backup was deleted since the listing, by the local rotation or by hand.
     *
     * @throws UnreadableConfigurationBackupException when the backup exists but cannot be read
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

    private function saveStatus(BackupDestinationStatusesOfRun $statusesOfRun, string $describedDestination, BackupDestinationStatus $status): void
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
