<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupReason;
use App\Exception\UnreadableConfigurationBackupException;
use App\Model\ConfigurationBackup;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Keeps the encrypted backups of the configuration in GEOLOC_DATA_DIR/backups, one file per backup.
 * Only the file names this store writes are listed, read or deleted: any other file in the directory is left alone.
 */
final readonly class ConfigurationBackupStore
{
    public const string BACKUP_ID_REQUIREMENT = '\d{8}T\d{6}\.\d{6}Z-[a-z]+(?:-[a-z]+)*-\d{1,9}maps';

    private const string BACKUP_ID_PATTERN = '/^(?<createdAt>\d{8}T\d{6}\.\d{6}Z)-(?<reason>[a-z]+(?:-[a-z]+)*)-(?<mapCount>\d{1,9})maps\z/';

    private const string BACKUP_TIMESTAMP_FORMAT = 'Ymd\THis.u\Z';

    private const string BACKUPS_DIRECTORY_NAME = 'backups';

    private const string BACKUP_FILE_EXTENSION = '.json.enc';

    private const string TEMPORARY_FILE_PREFIX = '.tmp-';

    private const int TEMPORARY_FILE_MAXIMUM_AGE_IN_SECONDS = 3600;

    private const int BACKUPS_DIRECTORY_PERMISSIONS = 0o700;

    private const int LOCK_MAXIMUM_WAIT_IN_SECONDS = 5;

    private const float LOCK_POLLING_INTERVAL_IN_SECONDS = 0.1;

    public const string CONFIGURATION_BACKUP_LOCK_NAME = 'configuration-backup';

    public const string DESTINATION_SYNCHRONIZATION_LOCK_NAME = 'backup-destination-sync';

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private FileEncrypter $fileEncrypter,
        private Filesystem $filesystem,
        private OwnerOnlyFileWriter $ownerOnlyFileWriter,
        private ClockInterface $clock,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
    ) {
    }

    /**
     * Runs the operation while holding a lock file in the backups directory, so every container sharing the volume waits for it,
     * up to LOCK_MAXIMUM_WAIT_IN_SECONDS.
     * Never call it from inside an operation it runs.
     *
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     *
     * @throws LockExceptionInterface|IOException LockConflictedException when another process still holds the lock after the wait
     */
    public function runExclusively(Closure $operation): mixed
    {
        $lock = $this->createLockInBackupsDirectory(self::CONFIGURATION_BACKUP_LOCK_NAME);
        $this->acquireWithinMaximumWait($lock);

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    /**
     * Holds another lock than runExclusively(), so sending backups to the destinations never delays a save.
     * Returns false without running the operation when another process holds the lock and $waitsForTheLock is false.
     *
     * @param Closure(): void $operation
     *
     * @throws LockExceptionInterface|IOException
     */
    public function runWhileSynchronizingDestinations(Closure $operation, bool $waitsForTheLock): bool
    {
        $lock = $this->createLockInBackupsDirectory(self::DESTINATION_SYNCHRONIZATION_LOCK_NAME);
        if (!$lock->acquire($waitsForTheLock)) {
            return false;
        }

        try {
            $operation();
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * Never decrypts a file.
     *
     * @return list<ConfigurationBackup> newest first
     */
    public function list(): array
    {
        $backupFilePaths = glob($this->getBackupsDirectoryPath() . '/*' . self::BACKUP_FILE_EXTENSION);
        if (false === $backupFilePaths) {
            return [];
        }

        $backups = [];
        foreach ($backupFilePaths as $backupFilePath) {
            $backupId = basename($backupFilePath, self::BACKUP_FILE_EXTENSION);
            $backup = $this->find($backupId);
            if (null !== $backup) {
                $backups[] = $backup;
            }
        }

        // The id starts with a fixed-width UTC timestamp, so the id order is the creation order.
        usort(
            $backups,
            static fn (ConfigurationBackup $firstBackup, ConfigurationBackup $secondBackup): int => strcmp($secondBackup->id, $firstBackup->id),
        );

        return $backups;
    }

    /**
     * Returns null when the id is not one this store writes, or when its file does not exist.
     */
    public function find(string $backupId): ?ConfigurationBackup
    {
        $backupIdParts = $this->parseBackupId($backupId);
        if (null === $backupIdParts) {
            return null;
        }

        $backupFilePath = $this->getBackupFilePath($backupId);
        clearstatcache(true, $backupFilePath);
        if (!is_file($backupFilePath)) {
            return null;
        }

        // The file can be deleted by another container between is_file() and filesize().
        $sizeInBytes = @filesize($backupFilePath);
        if (false === $sizeInBytes) {
            return null;
        }

        return new ConfigurationBackup(
            $backupId,
            $backupIdParts['createdAt'],
            $backupIdParts['reason'],
            $backupIdParts['mapCount'],
            $sizeInBytes,
        );
    }

    /**
     * Returns the backup id when the file name is one this store writes, such as "20261207T090000.000000Z-manual-1maps.json.enc".
     */
    public function parseBackupFileName(string $fileName): ?string
    {
        if (!str_ends_with($fileName, self::BACKUP_FILE_EXTENSION)) {
            return null;
        }

        $backupId = substr($fileName, 0, -strlen(self::BACKUP_FILE_EXTENSION));
        if (null === $this->parseBackupId($backupId)) {
            return null;
        }

        return $backupId;
    }

    public function buildBackupFileName(string $backupId): string
    {
        return $backupId . self::BACKUP_FILE_EXTENSION;
    }

    /**
     * @throws UnreadableConfigurationBackupException with $backupWasNotFound set when the backup does not exist, or no longer does
     */
    public function readEncryptedContents(string $backupId): string
    {
        if (null === $this->parseBackupId($backupId)) {
            throw UnreadableConfigurationBackupException::notFound($backupId);
        }

        try {
            return $this->filesystem->readFile($this->getBackupFilePath($backupId));
        } catch (IOException $exception) {
            if (null === $this->find($backupId)) {
                throw UnreadableConfigurationBackupException::notFound($backupId);
            }

            throw UnreadableConfigurationBackupException::cannotBeRead($backupId, $exception);
        }
    }

    /**
     * Returns null when the backup was deleted since the listing, by the local rotation or by hand.
     *
     * @throws UnreadableConfigurationBackupException when the backup exists but cannot be read
     */
    public function readEncryptedContentsUnlessDeleted(string $backupId): ?string
    {
        try {
            return $this->readEncryptedContents($backupId);
        } catch (UnreadableConfigurationBackupException $exception) {
            if ($exception->backupWasNotFound) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * @throws UnreadableConfigurationBackupException
     */
    public function readDecryptedContents(string $backupId): string
    {
        $encryptedContents = $this->readEncryptedContents($backupId);

        try {
            return $this->fileEncrypter->decryptContents($encryptedContents);
        } catch (KeyManagementExceptionInterface $exception) {
            throw UnreadableConfigurationBackupException::cannotBeDecrypted($backupId, $exception);
        }
    }

    /**
     * Call it inside runExclusively(): the new backup must stay the newest one.
     *
     * @throws IOException
     */
    public function write(string $plainConfigurationJson, ConfigurationBackupReason $reason, int $mapCount): ConfigurationBackup
    {
        $this->deleteTemporaryFilesOlderThanMaximumAge();

        $createdAt = $this->computeCreatedAtOfNextBackup();
        $backupId = sprintf('%s-%s-%dmaps', $createdAt->format(self::BACKUP_TIMESTAMP_FORMAT), $reason->value, $mapCount);
        $encryptedContents = $this->fileEncrypter->encryptContents($plainConfigurationJson);

        $this->ownerOnlyFileWriter->writeThroughTemporaryFile($this->getBackupFilePath($backupId), self::TEMPORARY_FILE_PREFIX, $encryptedContents, overwrite: false);

        return new ConfigurationBackup($backupId, $createdAt, $reason, $mapCount, strlen($encryptedContents));
    }

    /**
     * Returns false when the id is not one this store writes, or when its file does not exist.
     *
     * @throws LockExceptionInterface|IOException
     */
    public function delete(string $backupId): bool
    {
        if (null === $this->parseBackupId($backupId)) {
            return false;
        }

        return $this->runExclusively(function () use ($backupId): bool {
            if (null === $this->find($backupId)) {
                return false;
            }

            $this->filesystem->remove($this->getBackupFilePath($backupId));

            return true;
        });
    }

    /**
     * Call it inside runExclusively().
     *
     * @return list<ConfigurationBackup> the deleted backups
     *
     * @throws IOException
     */
    public function deleteAllButNewest(int $keptBackupCount): array
    {
        $deletedBackups = array_slice($this->list(), $keptBackupCount);

        foreach ($deletedBackups as $deletedBackup) {
            $this->filesystem->remove($this->getBackupFilePath($deletedBackup->id));
        }

        return $deletedBackups;
    }

    /**
     * A new backup is always strictly after the newest one, so the name order stays the creation order when the clock goes back.
     */
    private function computeCreatedAtOfNextBackup(): DateTimeImmutable
    {
        $createdAt = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

        $newestBackup = $this->list()[0] ?? null;
        if (null === $newestBackup || $createdAt > $newestBackup->createdAt) {
            return $createdAt;
        }

        return $newestBackup->createdAt->modify('+1 microsecond');
    }

    /**
     * Removes what an interrupted write left behind.
     */
    private function deleteTemporaryFilesOlderThanMaximumAge(): void
    {
        $temporaryFilePaths = glob($this->getBackupsDirectoryPath() . '/' . self::TEMPORARY_FILE_PREFIX . '*');
        if (false === $temporaryFilePaths) {
            return;
        }

        foreach ($temporaryFilePaths as $temporaryFilePath) {
            clearstatcache(true, $temporaryFilePath);
            $isOwnTemporaryFile = $this->ownerOnlyFileWriter->isTemporaryFileName(basename($temporaryFilePath), self::TEMPORARY_FILE_PREFIX)
                && is_file($temporaryFilePath)
                && !is_link($temporaryFilePath);
            if (!$isOwnTemporaryFile) {
                continue;
            }

            $lastModificationTimestamp = filemtime($temporaryFilePath);
            if (false === $lastModificationTimestamp) {
                continue;
            }

            if ($this->clock->now()->getTimestamp() - $lastModificationTimestamp > self::TEMPORARY_FILE_MAXIMUM_AGE_IN_SECONDS) {
                $this->filesystem->remove($temporaryFilePath);
            }
        }
    }

    /**
     * @throws LockConflictedException
     */
    private function acquireWithinMaximumWait(SharedLockInterface $lock): void
    {
        $giveUpAt = $this->clock->now()->modify(sprintf('+%d seconds', self::LOCK_MAXIMUM_WAIT_IN_SECONDS));

        while (!$lock->acquire(false)) {
            if ($this->clock->now() >= $giveUpAt) {
                throw new LockConflictedException(sprintf('The configuration backup lock is still held by another process after %d seconds.', self::LOCK_MAXIMUM_WAIT_IN_SECONDS));
            }

            $this->clock->sleep(self::LOCK_POLLING_INTERVAL_IN_SECONDS);
        }
    }

    /**
     * @return array{createdAt: DateTimeImmutable, reason: ConfigurationBackupReason, mapCount: int}|null
     */
    private function parseBackupId(string $backupId): ?array
    {
        if (1 !== preg_match(self::BACKUP_ID_PATTERN, $backupId, $backupIdMatches)) {
            return null;
        }

        $reason = ConfigurationBackupReason::tryFrom($backupIdMatches['reason']);
        if (null === $reason) {
            return null;
        }

        $createdAt = DateTimeImmutable::createFromFormat(self::BACKUP_TIMESTAMP_FORMAT, $backupIdMatches['createdAt'], new DateTimeZone('UTC'));
        // A date that does not exist, such as month 13, is shifted by createFromFormat(): formatting it back tells.
        if (false === $createdAt || $createdAt->format(self::BACKUP_TIMESTAMP_FORMAT) !== $backupIdMatches['createdAt']) {
            return null;
        }

        return [
            'createdAt' => $createdAt,
            'reason' => $reason,
            'mapCount' => (int) $backupIdMatches['mapCount'],
        ];
    }

    /**
     * @throws IOException
     */
    private function createLockInBackupsDirectory(string $lockName): SharedLockInterface
    {
        $backupsDirectoryPath = $this->getBackupsDirectoryPath();

        // FlockStore would create the directory readable by everyone.
        $this->filesystem->mkdir($backupsDirectoryPath, self::BACKUPS_DIRECTORY_PERMISSIONS);

        $lockFactory = new LockFactory(new FlockStore($backupsDirectoryPath));

        return $lockFactory->createLock($lockName);
    }

    private function getBackupFilePath(string $backupId): string
    {
        return $this->getBackupsDirectoryPath() . '/' . $this->buildBackupFileName($backupId);
    }

    private function getBackupsDirectoryPath(): string
    {
        $geolocDataDirectory = ($this->geolocDataDirectoryProvider)();

        return $geolocDataDirectory->path . '/' . self::BACKUPS_DIRECTORY_NAME;
    }
}
