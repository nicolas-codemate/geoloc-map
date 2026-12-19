<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Model\BackupTimeLimits;
use App\Model\ScheduledConfigurationBackupRun;
use Closure;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Keeps the last scheduled backup run in GEOLOC_DATA_DIR, so the web container can show what the scheduler container did.
 * The file holds dates and a result only, never a configuration content.
 * The scheduler container and the check-schedule command, which runs when it starts, both write it: a lock file in the same directory orders their writes.
 */
final readonly class ScheduledConfigurationBackupRunStore
{
    private const string RUN_FILE_NAME = 'scheduled-backup-run.json';

    private const string LOCK_NAME = 'scheduled-backup-run';

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private DataDirectoryJsonFile $dataDirectoryJsonFile,
        private ClockInterface $clock,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
    ) {
    }

    /**
     * @throws LockExceptionInterface|IOException LockConflictedException when another process still holds the lock after the wait
     */
    public function save(ScheduledConfigurationBackupRun $run): void
    {
        $this->runWhileHoldingTheLock(function () use ($run): void {
            $this->writeRun($run);
        });
    }

    /**
     * Reads the last run, asks for the run that replaces it and writes it, all while holding the lock.
     * The file is left as it is when the closure returns null.
     *
     * @param Closure(?ScheduledConfigurationBackupRun): ?ScheduledConfigurationBackupRun $buildReplacement
     *
     * @throws LockExceptionInterface|IOException LockConflictedException when another process still holds the lock after the wait
     */
    public function replaceLastRun(Closure $buildReplacement): void
    {
        $this->runWhileHoldingTheLock(function () use ($buildReplacement): void {
            $replacement = $buildReplacement($this->findLast());
            if (null !== $replacement) {
                $this->writeRun($replacement);
            }
        });
    }

    /**
     * Returns null when no run was stored, or when the file cannot be read back as a run.
     */
    public function findLast(): ?ScheduledConfigurationBackupRun
    {
        $storedValues = $this->dataDirectoryJsonFile->read($this->getRunFilePath());
        if (null === $storedValues) {
            return null;
        }

        return $this->buildRunFromStoredValues($storedValues);
    }

    /**
     * @param Closure(): void $operation
     *
     * @throws LockExceptionInterface|IOException
     */
    private function runWhileHoldingTheLock(Closure $operation): void
    {
        $dataDirectoryPath = $this->getDataDirectoryPath();
        // FlockStore would create a missing data directory, readable by everyone, where the run file cannot be written either.
        if (!is_dir($dataDirectoryPath)) {
            throw new IOException('The data directory does not exist: the scheduled backup run cannot be stored.', path: $dataDirectoryPath);
        }

        $lock = (new LockFactory(new FlockStore($dataDirectoryPath)))->createLock(self::LOCK_NAME);
        if (!BoundedLockWait::tryAcquire($lock, $this->clock, BackupTimeLimits::SCHEDULED_RUN_LOCK_MAXIMUM_WAIT_IN_SECONDS)) {
            throw new LockConflictedException(sprintf('The scheduled backup run lock is still held by another process after %d seconds.', BackupTimeLimits::SCHEDULED_RUN_LOCK_MAXIMUM_WAIT_IN_SECONDS));
        }

        try {
            $operation();
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws IOException
     */
    private function writeRun(ScheduledConfigurationBackupRun $run): void
    {
        $storedValues = [
            'ranAt' => null === $run->ranAt ? null : DataDirectoryJsonFile::formatStoredDate($run->ranAt),
            'status' => $run->status?->value,
            'nextRunAt' => DataDirectoryJsonFile::formatStoredDate($run->nextRunAt),
            'scheduleExpression' => $run->scheduleExpression,
        ];

        $this->dataDirectoryJsonFile->write($this->getRunFilePath(), $storedValues);
    }

    /**
     * @param array<mixed> $storedValues
     */
    private function buildRunFromStoredValues(array $storedValues): ?ScheduledConfigurationBackupRun
    {
        $storedKeys = ['ranAt', 'status', 'nextRunAt', 'scheduleExpression'];
        foreach ($storedKeys as $storedKey) {
            if (!array_key_exists($storedKey, $storedValues)) {
                return null;
            }
        }

        $nextRunAt = DataDirectoryJsonFile::parseStoredDate($storedValues['nextRunAt']);
        if (null === $nextRunAt) {
            return null;
        }

        $scheduleExpression = $storedValues['scheduleExpression'];
        if (!is_string($scheduleExpression)) {
            return null;
        }

        $storedRanAt = $storedValues['ranAt'];
        $storedStatus = $storedValues['status'];
        if (null === $storedRanAt && null === $storedStatus) {
            return new ScheduledConfigurationBackupRun(null, null, $nextRunAt, $scheduleExpression);
        }

        $ranAt = DataDirectoryJsonFile::parseStoredDate($storedRanAt);
        $status = is_string($storedStatus) ? ConfigurationBackupRecordingStatus::tryFrom($storedStatus) : null;
        if (null === $ranAt || null === $status) {
            return null;
        }

        return new ScheduledConfigurationBackupRun($ranAt, $status, $nextRunAt, $scheduleExpression);
    }

    private function getRunFilePath(): string
    {
        return $this->getDataDirectoryPath() . '/' . self::RUN_FILE_NAME;
    }

    private function getDataDirectoryPath(): string
    {
        $geolocDataDirectory = ($this->geolocDataDirectoryProvider)();

        return $geolocDataDirectory->path;
    }
}
