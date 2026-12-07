<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupRecordingStatus;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Keeps the last scheduled backup run in GEOLOC_DATA_DIR, so the web container can show what the scheduler container did.
 * The file holds dates and a result only, never a configuration content.
 */
final readonly class ScheduledConfigurationBackupRunStore
{
    private const string RUN_FILE_NAME = 'scheduled-backup-run.json';

    private const string TEMPORARY_FILE_PREFIX = '.scheduled-backup-run.json.tmp-';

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
     * @throws IOException
     */
    public function save(ScheduledConfigurationBackupRun $run): void
    {
        $runFileContents = json_encode(
            [
                'ranAt' => null === $run->ranAt ? null : $this->formatStoredDate($run->ranAt),
                'status' => $run->status?->value,
                'nextRunAt' => $this->formatStoredDate($run->nextRunAt),
            ],
            JSON_THROW_ON_ERROR,
        );

        $dataDirectoryPath = $this->getDataDirectoryPath();
        // OwnerOnlyFileWriter creates the file empty before writing it: the web container never reads a half-written run.
        $temporaryFilePath = $dataDirectoryPath . '/' . self::TEMPORARY_FILE_PREFIX . bin2hex(random_bytes(16));

        try {
            $this->ownerOnlyFileWriter->write($temporaryFilePath, $runFileContents);
            $this->filesystem->rename($temporaryFilePath, $dataDirectoryPath . '/' . self::RUN_FILE_NAME, overwrite: true);
        } catch (Throwable $exception) {
            $this->filesystem->remove($temporaryFilePath);

            throw $exception;
        }
    }

    /**
     * Returns null when no run was stored, or when the file cannot be read back as a run.
     */
    public function findLast(): ?ScheduledConfigurationBackupRun
    {
        $runFilePath = $this->getDataDirectoryPath() . '/' . self::RUN_FILE_NAME;
        clearstatcache(true, $runFilePath);
        if (!is_file($runFilePath)) {
            return null;
        }

        try {
            $runFileContents = $this->filesystem->readFile($runFilePath);
        } catch (IOException) {
            return null;
        }

        try {
            $storedValues = json_decode($runFileContents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($storedValues)) {
            return null;
        }

        return $this->buildRunFromStoredValues($storedValues);
    }

    /**
     * @param array<mixed> $storedValues
     */
    private function buildRunFromStoredValues(array $storedValues): ?ScheduledConfigurationBackupRun
    {
        if (!array_key_exists('ranAt', $storedValues) || !array_key_exists('status', $storedValues) || !array_key_exists('nextRunAt', $storedValues)) {
            return null;
        }

        $nextRunAt = $this->parseStoredDate($storedValues['nextRunAt']);
        if (null === $nextRunAt) {
            return null;
        }

        $storedRanAt = $storedValues['ranAt'];
        $storedStatus = $storedValues['status'];
        if (null === $storedRanAt && null === $storedStatus) {
            return new ScheduledConfigurationBackupRun(null, null, $nextRunAt);
        }

        $ranAt = $this->parseStoredDate($storedRanAt);
        $status = is_string($storedStatus) ? ConfigurationBackupRecordingStatus::tryFrom($storedStatus) : null;
        if (null === $ranAt || null === $status) {
            return null;
        }

        return new ScheduledConfigurationBackupRun($ranAt, $status, $nextRunAt);
    }

    private function formatStoredDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format(self::STORED_DATE_FORMAT);
    }

    private function parseStoredDate(mixed $storedDate): ?DateTimeImmutable
    {
        if (!is_string($storedDate)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(self::STORED_DATE_FORMAT, $storedDate, new DateTimeZone('UTC'));
        // A date that does not exist, such as month 13, is shifted by createFromFormat(): formatting it back tells.
        if (false === $date || $date->format(self::STORED_DATE_FORMAT) !== $storedDate) {
            return null;
        }

        return $date;
    }

    private function getDataDirectoryPath(): string
    {
        $geolocDataDirectory = ($this->geolocDataDirectoryProvider)();

        return $geolocDataDirectory->path;
    }
}
