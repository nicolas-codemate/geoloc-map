<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestination;
use App\Model\BackupDestinationStatus;
use App\Model\EmailRecipientDeliveryStatus;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * Keeps the last send result of each backup destination in GEOLOC_DATA_DIR, so the web container can show what the scheduler container did.
 * The file holds dates and a cause per destination, keyed by BackupDestination::getStatusFileKey(), never a credential.
 * The e-mail destination is one entry whatever its list of recipients, and also holds, per recipient, the id of the last backup sent to it: the next run sends it the backups newer than that one.
 * The record of a recipient removed from the list stays, so that a recipient added again, or shared by two containers with different lists, never receives a backup twice.
 */
final readonly class BackupDestinationStatusStore
{
    private const string STATUS_FILE_NAME = 'backup-destination-status.json';

    /**
     * @param Closure(): GeolocDataDirectory $geolocDataDirectoryProvider
     */
    public function __construct(
        private DataDirectoryJsonFile $dataDirectoryJsonFile,
        #[AutowireServiceClosure(GeolocDataDirectory::class)]
        private Closure $geolocDataDirectoryProvider,
        private ConfigurationBackupStore $configurationBackupStore,
    ) {
    }

    /**
     * Returns no status when the file is missing or cannot be read back; an entry that cannot be read back is left out.
     *
     * @return array<string, BackupDestinationStatus> keyed by BackupDestination::getStatusFileKey()
     */
    public function findAll(): array
    {
        $storedEntries = $this->dataDirectoryJsonFile->read($this->getStatusFilePath());
        if (null === $storedEntries) {
            return [];
        }

        $statusesByStatusFileKey = [];
        foreach ($storedEntries as $statusFileKey => $storedValues) {
            if (!is_string($statusFileKey) || !is_array($storedValues)) {
                continue;
            }

            $status = $this->buildStatusFromStoredValues($storedValues);
            if (null !== $status) {
                $statusesByStatusFileKey[$statusFileKey] = $status;
            }
        }

        return $statusesByStatusFileKey;
    }

    /**
     * Reads the statuses once, to keep them in memory for one synchronization run.
     * The statuses of the destinations this container does not configure are saved back unchanged: another container sharing GEOLOC_DATA_DIR may configure them.
     *
     * @param list<BackupDestination> $configuredDestinations in configuration order
     */
    public function loadForRun(array $configuredDestinations): BackupDestinationStatusesOfRun
    {
        $storedStatusesByStatusFileKey = $this->findAll();

        $statusesByDescribedDestination = [];
        $statusFileKeysByDescribedDestination = [];
        foreach ($configuredDestinations as $configuredDestination) {
            $describedDestination = $configuredDestination->describe();
            $statusFileKey = $configuredDestination->getStatusFileKey();
            $statusesByDescribedDestination[$describedDestination] = $storedStatusesByStatusFileKey[$statusFileKey] ?? null;
            $statusFileKeysByDescribedDestination[$describedDestination] = $statusFileKey;
        }

        $statusesOfUnconfiguredDestinationsByStatusFileKey = array_diff_key($storedStatusesByStatusFileKey, array_flip($statusFileKeysByDescribedDestination));

        return new BackupDestinationStatusesOfRun($this, $statusesByDescribedDestination, $statusFileKeysByDescribedDestination, $statusesOfUnconfiguredDestinationsByStatusFileKey);
    }

    /**
     * Replaces the whole file.
     * Call it while holding the destination synchronization lock: two runs saving at once would lose one status.
     *
     * @param array<string, BackupDestinationStatus> $statusesByStatusFileKey keyed by BackupDestination::getStatusFileKey()
     *
     * @throws IOException
     */
    public function saveAll(array $statusesByStatusFileKey): void
    {
        $storedEntries = array_map($this->buildStoredValues(...), $statusesByStatusFileKey);

        $this->dataDirectoryJsonFile->write($this->getStatusFilePath(), $storedEntries, JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT);
    }

    /**
     * @return array{lastAttemptedAt: ?string, lastSucceededAt: ?string, lastFailedAt: ?string, lastFailure: ?string, recipients: array<string, array{lastSentBackupId: ?string, firstMissedBackupId: ?string, lastRefusedAt: ?string}>}
     */
    private function buildStoredValues(BackupDestinationStatus $status): array
    {
        $storedRecipients = [];
        foreach ($status->emailRecipientStatuses as $recipientAddress => $recipientStatus) {
            $storedRecipients[$recipientAddress] = [
                'lastSentBackupId' => $recipientStatus->lastSentBackupId,
                'firstMissedBackupId' => $recipientStatus->firstMissedBackupId,
                'lastRefusedAt' => $this->formatNullableStoredDate($recipientStatus->lastRefusedAt),
            ];
        }

        return [
            'lastAttemptedAt' => $this->formatNullableStoredDate($status->lastAttemptedAt),
            'lastSucceededAt' => $this->formatNullableStoredDate($status->lastSucceededAt),
            'lastFailedAt' => $this->formatNullableStoredDate($status->lastFailedAt),
            'lastFailure' => $status->lastFailure?->value,
            'recipients' => $storedRecipients,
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

        $emailRecipientStatuses = $this->parseStoredRecipientStatuses($storedValues);
        if (null === $emailRecipientStatuses) {
            return null;
        }

        try {
            return new BackupDestinationStatus($lastAttemptedAt, $lastSucceededAt, $lastFailedAt, $lastFailure, $emailRecipientStatuses);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array<mixed> $storedValues
     *
     * @return array<string, EmailRecipientDeliveryStatus>|null null when the stored recipients are missing or cannot be read back
     */
    private function parseStoredRecipientStatuses(array $storedValues): ?array
    {
        if (!array_key_exists('recipients', $storedValues)) {
            return null;
        }

        $storedRecipients = $storedValues['recipients'];
        if (!is_array($storedRecipients)) {
            return null;
        }

        $emailRecipientStatuses = [];
        foreach ($storedRecipients as $recipientAddress => $storedRecipientValues) {
            if (!is_string($recipientAddress) || !is_array($storedRecipientValues)) {
                return null;
            }

            $recipientStatus = $this->buildRecipientStatusFromStoredValues($storedRecipientValues);
            if (null === $recipientStatus) {
                return null;
            }

            $emailRecipientStatuses[$recipientAddress] = $recipientStatus;
        }

        return $emailRecipientStatuses;
    }

    /**
     * @param array<mixed> $storedRecipientValues
     */
    private function buildRecipientStatusFromStoredValues(array $storedRecipientValues): ?EmailRecipientDeliveryStatus
    {
        $storedKeys = ['lastSentBackupId', 'firstMissedBackupId', 'lastRefusedAt'];
        foreach ($storedKeys as $storedKey) {
            if (!array_key_exists($storedKey, $storedRecipientValues)) {
                return null;
            }
        }

        $lastSentBackupId = $this->parseOptionalStoredBackupId($storedRecipientValues['lastSentBackupId']);
        $firstMissedBackupId = $this->parseOptionalStoredBackupId($storedRecipientValues['firstMissedBackupId']);
        $lastRefusedAt = $this->parseNullableStoredDate($storedRecipientValues['lastRefusedAt']);
        if (false === $lastSentBackupId || false === $firstMissedBackupId || false === $lastRefusedAt) {
            return null;
        }

        try {
            return new EmailRecipientDeliveryStatus($lastSentBackupId, $firstMissedBackupId, $lastRefusedAt);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return string|false|null false when the stored value is neither null nor a snapshot id
     */
    private function parseOptionalStoredBackupId(mixed $storedBackupId): string|false|null
    {
        if (null === $storedBackupId) {
            return null;
        }

        if (!is_string($storedBackupId)) {
            return false;
        }

        $parsedBackupId = $this->configurationBackupStore->parseBackupFileName($this->configurationBackupStore->buildBackupFileName($storedBackupId));

        return $parsedBackupId ?? false;
    }

    private function formatNullableStoredDate(?DateTimeImmutable $date): ?string
    {
        if (null === $date) {
            return null;
        }

        return DataDirectoryJsonFile::formatStoredDate($date);
    }

    /**
     * @return DateTimeImmutable|false|null false when the stored value is neither null nor a date in the stored format
     */
    private function parseNullableStoredDate(mixed $storedDate): DateTimeImmutable|false|null
    {
        if (null === $storedDate) {
            return null;
        }

        return DataDirectoryJsonFile::parseStoredDate($storedDate) ?? false;
    }

    private function getStatusFilePath(): string
    {
        return $this->getDataDirectoryPath() . '/' . self::STATUS_FILE_NAME;
    }

    private function getDataDirectoryPath(): string
    {
        $geolocDataDirectory = ($this->geolocDataDirectoryProvider)();

        return $geolocDataDirectory->path;
    }
}
