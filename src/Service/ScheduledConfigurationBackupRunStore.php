<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupRecordingStatus;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * Keeps the last scheduled backup run in GEOLOC_DATA_DIR, so the web container can show what the scheduler container did.
 * The file holds dates and a result only, never a configuration content.
 */
final readonly class ScheduledConfigurationBackupRunStore
{
    private const string RUN_FILE_NAME = 'scheduled-backup-run.json';

    private const string TEMPORARY_FILE_PREFIX = '.scheduled-backup-run.json.tmp-';

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private DataDirectoryJsonFile $dataDirectoryJsonFile,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
    ) {
    }

    /**
     * @throws IOException
     */
    public function save(ScheduledConfigurationBackupRun $run): void
    {
        $storedValues = [
            'ranAt' => null === $run->ranAt ? null : DataDirectoryJsonFile::formatStoredDate($run->ranAt),
            'status' => $run->status?->value,
            'nextRunAt' => DataDirectoryJsonFile::formatStoredDate($run->nextRunAt),
        ];

        $this->dataDirectoryJsonFile->write($this->getRunFilePath(), self::TEMPORARY_FILE_PREFIX, $storedValues);
    }

    /**
     * Returns null when no run was stored, or when the file cannot be read back as a run.
     */
    public function findLast(): ?ScheduledConfigurationBackupRun
    {
        $runFilePath = $this->getRunFilePath();
        clearstatcache(true, $runFilePath);
        if (!is_file($runFilePath)) {
            return null;
        }

        $storedValues = $this->dataDirectoryJsonFile->read($runFilePath);
        if (null === $storedValues) {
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

        $nextRunAt = DataDirectoryJsonFile::parseStoredDate($storedValues['nextRunAt']);
        if (null === $nextRunAt) {
            return null;
        }

        $storedRanAt = $storedValues['ranAt'];
        $storedStatus = $storedValues['status'];
        if (null === $storedRanAt && null === $storedStatus) {
            return new ScheduledConfigurationBackupRun(null, null, $nextRunAt);
        }

        $ranAt = DataDirectoryJsonFile::parseStoredDate($storedRanAt);
        $status = is_string($storedStatus) ? ConfigurationBackupRecordingStatus::tryFrom($storedStatus) : null;
        if (null === $ranAt || null === $status) {
            return null;
        }

        return new ScheduledConfigurationBackupRun($ranAt, $status, $nextRunAt);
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
