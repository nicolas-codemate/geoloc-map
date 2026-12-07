<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Exception\BackupDestinationCheckFailedException;
use App\Exception\BackupDestinationTimeBudgetSpentException;
use App\Exception\UnreadableConfigurationBackupException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationStatus;
use App\Model\BackupDestinationSynchronizationOutcome;
use App\Model\BackupDestinationTimeBudget;
use Closure;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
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
        private BackupDestinationRootDirectoryChecker $backupDestinationRootDirectoryChecker,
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

            $timeBudget = null;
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
     *
     * @param non-empty-list<BackupDestination> $destinations
     *
     * @return list<BackupDestinationSynchronizationOutcome> in configuration order
     */
    private function runPasses(array $destinations, int $retentionCount, ?BackupDestinationTimeBudget $timeBudget): array
    {
        $outcomesByDescribedDestination = [];

        for ($passNumber = 1; $passNumber <= self::MAXIMUM_PASS_COUNT; ++$passNumber) {
            $newestLocalBackupIdBeforePass = $this->findNewestLocalBackupId();

            foreach ($this->runOnePass($destinations, $retentionCount, $timeBudget) as $passOutcome) {
                $describedDestination = $passOutcome->describedDestination;
                $outcomesByDescribedDestination[$describedDestination] = array_key_exists($describedDestination, $outcomesByDescribedDestination)
                    ? $outcomesByDescribedDestination[$describedDestination]->combineWithLaterPass($passOutcome)
                    : $passOutcome;
            }

            $newestLocalBackupIdAfterPass = $this->findNewestLocalBackupId();
            if ($this->isTimeBudgetSpent($timeBudget) || $newestLocalBackupIdAfterPass === $newestLocalBackupIdBeforePass) {
                break;
            }
        }

        $outcomes = [];
        foreach ($destinations as $destination) {
            $outcome = $outcomesByDescribedDestination[$destination->describe()];
            if ($outcome->missedBackupRecordedDuringThePass) {
                $this->logger->warning(sprintf(
                    'Backup destination "%s": a snapshot recorded during this run was not sent, the next run sends it',
                    $outcome->describedDestination,
                ));
            }

            $outcomes[] = $outcome;
        }

        return $outcomes;
    }

    /**
     * @param non-empty-list<BackupDestination> $destinations
     *
     * @return list<BackupDestinationSynchronizationOutcome>
     */
    private function runOnePass(array $destinations, int $retentionCount, ?BackupDestinationTimeBudget $timeBudget): array
    {
        $statusesByDescribedDestination = $this->backupDestinationStatusStore->findAll();
        $configuredDescribedDestinations = array_map(
            static fn (BackupDestination $destination): string => $destination->describe(),
            $destinations,
        );

        $passOutcomes = [];
        foreach ($this->orderLeastRecentlyAttemptedFirst($destinations, $statusesByDescribedDestination) as $destination) {
            $describedDestination = $destination->describe();

            if (null !== $timeBudget && $timeBudget->isSpentAt($this->clock->now())) {
                $this->logTimeBudgetSpent($describedDestination, $timeBudget);
                $passOutcomes[] = new BackupDestinationSynchronizationOutcome($describedDestination, 0, 0, null, false);

                continue;
            }

            $previousStatus = $statusesByDescribedDestination[$describedDestination] ?? BackupDestinationStatus::neverAttempted();
            $passOutcomes[] = $this->synchronizeDestination($destination, $previousStatus, $configuredDescribedDestinations, $retentionCount, $timeBudget);
        }

        return $passOutcomes;
    }

    /**
     * @param list<string> $configuredDescribedDestinations
     */
    private function synchronizeDestination(
        BackupDestination $destination,
        BackupDestinationStatus $previousStatus,
        array $configuredDescribedDestinations,
        int $retentionCount,
        ?BackupDestinationTimeBudget $timeBudget,
    ): BackupDestinationSynchronizationOutcome {
        $describedDestination = $destination->describe();
        $sentBackupSizesById = [];
        $deletedBackupIds = [];
        $newestListedLocalBackupId = null;
        $firstFailure = null;

        try {
            // Inside the try: the factory throws when the private key file cannot be read.
            $filesystem = new Filesystem($this->backupDestinationFilesystemAdapterFactory->createFilesystemAdapter($destination));

            $this->backupDestinationRootDirectoryChecker->checkRootDirectoryExists($destination, $filesystem);

            $this->assertTimeBudgetLeft($timeBudget);
            $remoteBackupSizesById = $this->listRemoteBackupSizesById($filesystem);
            $localBackupsById = $this->listLocalBackupsById();
            $newestListedLocalBackupId = array_key_first($localBackupsById);
            $targetBackupIds = $this->computeTargetBackupIds(array_keys($remoteBackupSizesById), array_keys($localBackupsById), $retentionCount);

            foreach ($targetBackupIds as $targetBackupId) {
                $localBackup = $localBackupsById[$targetBackupId] ?? null;
                if (null === $localBackup || $this->isListedWithSize($remoteBackupSizesById, $targetBackupId, $localBackup->sizeInBytes)) {
                    continue;
                }

                $this->assertTimeBudgetLeft($timeBudget);

                try {
                    $encryptedContents = $this->readLocalEncryptedContents($targetBackupId);
                    if (null !== $encryptedContents) {
                        $filesystem->write($targetBackupId . ConfigurationBackupStore::BACKUP_FILE_EXTENSION, $encryptedContents);
                        $sentBackupSizesById[$targetBackupId] = strlen($encryptedContents);
                    }
                } catch (Throwable $exception) {
                    if ($this->backupDestinationFailureClassifier->classify($exception)->concernsTheWholeDestination()) {
                        throw $exception;
                    }

                    // One snapshot that cannot be read or written keeps neither the other ones from being sent nor the rotation from running.
                    $firstFailure ??= $exception;
                }
            }

            foreach (array_keys($remoteBackupSizesById) as $remoteBackupId) {
                if (in_array($remoteBackupId, $targetBackupIds, true)) {
                    continue;
                }

                $this->assertTimeBudgetLeft($timeBudget);
                $filesystem->delete($remoteBackupId . ConfigurationBackupStore::BACKUP_FILE_EXTENSION);
                $deletedBackupIds[] = $remoteBackupId;
            }

            if ([] !== $sentBackupSizesById || [] !== $deletedBackupIds) {
                $this->assertTimeBudgetLeft($timeBudget);
                $this->confirmOperationsByListing($filesystem, $sentBackupSizesById, $deletedBackupIds);
            }
        } catch (BackupDestinationTimeBudgetSpentException $exception) {
            $this->logTimeBudgetSpent($describedDestination, $exception->timeBudget);

            if (null === $firstFailure) {
                $this->saveStatus($describedDestination, $previousStatus->withInterruptedAttempt($this->clock->now()), $configuredDescribedDestinations);

                return new BackupDestinationSynchronizationOutcome($describedDestination, count($sentBackupSizesById), count($deletedBackupIds), null, false);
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
            $this->saveStatus($describedDestination, $previousStatus->withFailure($this->clock->now(), $failure), $configuredDescribedDestinations);

            return new BackupDestinationSynchronizationOutcome($describedDestination, count($sentBackupSizesById), count($deletedBackupIds), $failure, true);
        }

        $this->logger->info(sprintf(
            'Backup destination "%s": %d snapshots sent, %d deleted by remote rotation',
            $describedDestination,
            count($sentBackupSizesById),
            count($deletedBackupIds),
        ));

        if ($this->isLocalBackupRecordedAfter($newestListedLocalBackupId)) {
            // A success dated now would cover a snapshot that the destination does not hold.
            $this->saveStatus($describedDestination, $previousStatus->withInterruptedAttempt($this->clock->now()), $configuredDescribedDestinations);

            return new BackupDestinationSynchronizationOutcome($describedDestination, count($sentBackupSizesById), count($deletedBackupIds), null, true, missedBackupRecordedDuringThePass: true);
        }

        $this->saveStatus($describedDestination, $previousStatus->withSuccess($this->clock->now()), $configuredDescribedDestinations);

        return new BackupDestinationSynchronizationOutcome($describedDestination, count($sentBackupSizesById), count($deletedBackupIds), null, true);
    }

    /**
     * Reads the sizes from the listing itself: on S3, asking the size of one file needs s3:GetObject, outside the documented policy.
     *
     * @return array<string, ?int> listed size of each remote snapshot, by backup id
     */
    private function listRemoteBackupSizesById(Filesystem $filesystem): array
    {
        $remoteBackupSizesById = [];
        foreach ($filesystem->listContents('', false) as $storageAttributes) {
            if (!$storageAttributes instanceof FileAttributes) {
                continue;
            }

            $backupId = $this->configurationBackupStore->parseBackupFileName(basename($storageAttributes->path()));
            if (null !== $backupId) {
                $remoteBackupSizesById[$backupId] = $storageAttributes->fileSize();
            }
        }

        return $remoteBackupSizesById;
    }

    /**
     * @return array<string, ConfigurationBackup>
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
     * A listing without size, which no supported storage gives, counts as the right size rather than sending the file at every run.
     *
     * @param array<string, ?int> $listedBackupSizesById
     */
    private function isListedWithSize(array $listedBackupSizesById, string $backupId, int $expectedSizeInBytes): bool
    {
        if (!array_key_exists($backupId, $listedBackupSizesById)) {
            return false;
        }

        $listedSizeInBytes = $listedBackupSizesById[$backupId];

        return null === $listedSizeInBytes || $listedSizeInBytes === $expectedSizeInBytes;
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
            if (null === $this->configurationBackupStore->find($backupId)) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * The SFTP adapter reports no error when the server refuses a delete, and lists nothing when the listing fails: one new listing tells both.
     *
     * @param array<string, int> $sentBackupSizesById
     * @param list<string> $deletedBackupIds
     *
     * @throws BackupDestinationCheckFailedException
     */
    private function confirmOperationsByListing(Filesystem $filesystem, array $sentBackupSizesById, array $deletedBackupIds): void
    {
        $listedBackupSizesById = $this->listRemoteBackupSizesById($filesystem);

        foreach ($sentBackupSizesById as $sentBackupId => $sentSizeInBytes) {
            if (!$this->isListedWithSize($listedBackupSizesById, $sentBackupId, $sentSizeInBytes)) {
                throw BackupDestinationCheckFailedException::operationsNotConfirmedByListing();
            }
        }

        foreach ($deletedBackupIds as $deletedBackupId) {
            if (array_key_exists($deletedBackupId, $listedBackupSizesById)) {
                throw BackupDestinationCheckFailedException::operationsNotConfirmedByListing();
            }
        }
    }

    /**
     * Never attempted first, then the least recently attempted: a slow destination that spent the time budget runs after the others next time.
     *
     * @param non-empty-list<BackupDestination> $destinations
     * @param array<string, BackupDestinationStatus> $statusesByDescribedDestination
     *
     * @return non-empty-list<BackupDestination>
     */
    private function orderLeastRecentlyAttemptedFirst(array $destinations, array $statusesByDescribedDestination): array
    {
        $orderedDestinations = $destinations;

        // usort() keeps the configuration order between destinations with the same last attempt.
        usort(
            $orderedDestinations,
            static function (BackupDestination $firstDestination, BackupDestination $secondDestination) use ($statusesByDescribedDestination): int {
                $firstLastAttemptedAt = ($statusesByDescribedDestination[$firstDestination->describe()] ?? null)?->lastAttemptedAt;
                $secondLastAttemptedAt = ($statusesByDescribedDestination[$secondDestination->describe()] ?? null)?->lastAttemptedAt;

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

    /**
     * @param list<string> $configuredDescribedDestinations
     */
    private function saveStatus(string $describedDestination, BackupDestinationStatus $status, array $configuredDescribedDestinations): void
    {
        try {
            $this->backupDestinationStatusStore->saveOne($describedDestination, $status, $configuredDescribedDestinations);
        } catch (Throwable $exception) {
            $this->logger->error(sprintf(
                'Backup destination "%s": the send result could not be saved (%s)',
                $describedDestination,
                $this->backupDestinationFailureClassifier->describeForLog($exception),
            ));
        }
    }

    private function findNewestLocalBackupId(): ?string
    {
        $newestLocalBackup = $this->configurationBackupStore->list()[0] ?? null;

        return $newestLocalBackup?->id;
    }

    private function isLocalBackupRecordedAfter(?string $newestListedLocalBackupId): bool
    {
        $newestLocalBackupId = $this->findNewestLocalBackupId();
        if (null === $newestLocalBackupId) {
            return false;
        }

        // The id starts with a fixed-width UTC timestamp, so the id order is the creation order.
        return null === $newestListedLocalBackupId || strcmp($newestLocalBackupId, $newestListedLocalBackupId) > 0;
    }

    /**
     * @throws BackupDestinationTimeBudgetSpentException
     */
    private function assertTimeBudgetLeft(?BackupDestinationTimeBudget $timeBudget): void
    {
        if (null !== $timeBudget && $timeBudget->isSpentAt($this->clock->now())) {
            throw new BackupDestinationTimeBudgetSpentException($timeBudget);
        }
    }

    private function isTimeBudgetSpent(?BackupDestinationTimeBudget $timeBudget): bool
    {
        return null !== $timeBudget && $timeBudget->isSpentAt($this->clock->now());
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
