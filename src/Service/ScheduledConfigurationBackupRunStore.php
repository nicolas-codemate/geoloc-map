<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Model\ScheduledConfigurationBackupRun;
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
            'scheduleExpression' => $run->scheduleExpression,
        ];

        $this->dataDirectoryJsonFile->write($this->getRunFilePath(), $storedValues);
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
