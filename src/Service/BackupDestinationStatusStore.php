<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestinationStatus;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Keeps the last send result of each backup destination in GEOLOC_DATA_DIR, so the web container can show what the scheduler container did.
 * The file holds dates and a cause per destination, keyed by BackupDestination::describe(), never a credential.
 */
final readonly class BackupDestinationStatusStore
{
    private const string STATUS_FILE_NAME = 'backup-destination-status.json';

    private const string TEMPORARY_FILE_PREFIX = '.backup-destination-status.json.tmp-';

    private const string STORED_DATE_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private Filesystem $filesystem,
        private OwnerOnlyFileWriter $ownerOnlyFileWriter,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
    ) {
    }

    /**
     * Returns no status when the file is missing or cannot be read back; an entry that cannot be read back is left out.
     *
     * @return array<string, BackupDestinationStatus> keyed by BackupDestination::describe()
     */
    public function findAll(): array
    {
        $statusFilePath = $this->getDataDirectoryPath() . '/' . self::STATUS_FILE_NAME;
        clearstatcache(true, $statusFilePath);
        if (!is_file($statusFilePath)) {
            return [];
        }

        try {
            $statusFileContents = $this->filesystem->readFile($statusFilePath);
        } catch (IOException) {
            return [];
        }

        try {
            $storedEntries = json_decode($statusFileContents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($storedEntries)) {
            return [];
        }

        $statusesByDescribedDestination = [];
        foreach ($storedEntries as $describedDestination => $storedValues) {
            if (!is_string($describedDestination) || !is_array($storedValues)) {
                continue;
            }

            $status = $this->buildStatusFromStoredValues($storedValues);
            if (null !== $status) {
                $statusesByDescribedDestination[$describedDestination] = $status;
            }
        }

        return $statusesByDescribedDestination;
    }

    /**
     * Replaces the status of one destination and drops the destinations no longer configured.
     * Call it while holding the destination synchronization lock: two runs saving at once would lose one status.
     *
     * @param list<string> $configuredDescribedDestinations BackupDestination::describe() of every configured destination, in configuration order
     *
     * @throws IOException
     * @throws InvalidArgumentException when $describedDestination is not among $configuredDescribedDestinations
     */
    public function saveOne(string $describedDestination, BackupDestinationStatus $status, array $configuredDescribedDestinations): void
    {
        if (!in_array($describedDestination, $configuredDescribedDestinations, true)) {
            throw new InvalidArgumentException(sprintf('The backup destination "%s" is not configured: its status would be dropped.', $describedDestination));
        }

        $statusesByDescribedDestination = $this->findAll();
        $statusesByDescribedDestination[$describedDestination] = $status;

        $storedEntries = [];
        foreach ($configuredDescribedDestinations as $configuredDescribedDestination) {
            if (!array_key_exists($configuredDescribedDestination, $statusesByDescribedDestination)) {
                continue;
            }

            $storedEntries[$configuredDescribedDestination] = $this->buildStoredValues($statusesByDescribedDestination[$configuredDescribedDestination]);
        }

        $this->writeStatusFile(json_encode($storedEntries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @throws IOException
     */
    private function writeStatusFile(string $statusFileContents): void
    {
        $dataDirectoryPath = $this->getDataDirectoryPath();
        // OwnerOnlyFileWriter creates the file empty before writing it: the web container never reads a half-written status.
        $temporaryFilePath = $dataDirectoryPath . '/' . self::TEMPORARY_FILE_PREFIX . bin2hex(random_bytes(16));

        try {
            $this->ownerOnlyFileWriter->write($temporaryFilePath, $statusFileContents);
            $this->filesystem->rename($temporaryFilePath, $dataDirectoryPath . '/' . self::STATUS_FILE_NAME, overwrite: true);
        } catch (Throwable $exception) {
            $this->filesystem->remove($temporaryFilePath);

            throw $exception;
        }
    }

    /**
     * @return array{lastAttemptedAt: ?string, lastSucceededAt: ?string, lastFailedAt: ?string, lastFailure: ?string}
     */
    private function buildStoredValues(BackupDestinationStatus $status): array
    {
        return [
            'lastAttemptedAt' => $this->formatNullableStoredDate($status->lastAttemptedAt),
            'lastSucceededAt' => $this->formatNullableStoredDate($status->lastSucceededAt),
            'lastFailedAt' => $this->formatNullableStoredDate($status->lastFailedAt),
            'lastFailure' => $status->lastFailure?->value,
        ];
    }

    /**
     * @param array<mixed> $storedValues
     */
    private function buildStatusFromStoredValues(array $storedValues): ?BackupDestinationStatus
    {
        $storedKeys = ['lastAttemptedAt', 'lastSucceededAt', 'lastFailedAt', 'lastFailure'];
        foreach ($storedKeys as $storedKey) {
            if (!array_key_exists($storedKey, $storedValues)) {
                return null;
            }
        }

        $lastAttemptedAt = $this->parseNullableStoredDate($storedValues['lastAttemptedAt']);
        $lastSucceededAt = $this->parseNullableStoredDate($storedValues['lastSucceededAt']);
        $lastFailedAt = $this->parseNullableStoredDate($storedValues['lastFailedAt']);
        if (false === $lastAttemptedAt || false === $lastSucceededAt || false === $lastFailedAt) {
            return null;
        }

        $storedLastFailure = $storedValues['lastFailure'];
        $lastFailure = null;
        if (null !== $storedLastFailure) {
            $lastFailure = is_string($storedLastFailure) ? BackupDestinationFailure::tryFrom($storedLastFailure) : null;
            if (null === $lastFailure) {
                return null;
            }
        }

        try {
            return new BackupDestinationStatus($lastAttemptedAt, $lastSucceededAt, $lastFailedAt, $lastFailure);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function formatNullableStoredDate(?DateTimeImmutable $date): ?string
    {
        if (null === $date) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::STORED_DATE_FORMAT);
    }

    /**
     * @return DateTimeImmutable|false|null false when the stored value is neither null nor a date in the stored format
     */
    private function parseNullableStoredDate(mixed $storedDate): DateTimeImmutable|false|null
    {
        if (null === $storedDate) {
            return null;
        }

        if (!is_string($storedDate)) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat(self::STORED_DATE_FORMAT, $storedDate, new DateTimeZone('UTC'));
        // A date that does not exist, such as month 13, is shifted by createFromFormat(): formatting it back tells.
        if (false === $date || $date->format(self::STORED_DATE_FORMAT) !== $storedDate) {
            return false;
        }

        return $date;
    }

    private function getDataDirectoryPath(): string
    {
        $geolocDataDirectory = ($this->geolocDataDirectoryProvider)();

        return $geolocDataDirectory->path;
    }
}
