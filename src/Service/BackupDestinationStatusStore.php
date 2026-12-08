<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationType;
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
 * The file holds dates and a cause per destination, keyed by BackupDestination::describe(), never a credential.
 * An e-mail destination also holds, per recipient, the id of the last snapshot sent to it: the next run sends it the snapshots newer than that one.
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
     * @return array<string, BackupDestinationStatus> keyed by BackupDestination::describe()
     */
    public function findAll(): array
    {
        $storedEntries = $this->dataDirectoryJsonFile->read($this->getStatusFilePath());
        if (null === $storedEntries) {
            return [];
        }

        $statusesByDescribedDestination = [];
        foreach ($storedEntries as $describedDestination => $storedValues) {
            if (!is_string($describedDestination) || !is_array($storedValues)) {
                continue;
            }

            $status = $this->buildStatusFromStoredValues($describedDestination, $storedValues);
            if (null !== $status) {
                $statusesByDescribedDestination[$describedDestination] = $status;
            }
        }

        return $statusesByDescribedDestination;
    }

    /**
     * Reads the statuses once, to keep them in memory for one synchronization run.
     * The destinations no longer configured are left out, so the first save of the run drops them from the file.
     * An e-mail destination whose list of recipients changed has a new key: it takes over the recipients of the stored e-mail entry.
     *
     * @param list<BackupDestination> $configuredDestinations in configuration order
     */
    public function loadForRun(array $configuredDestinations): BackupDestinationStatusesOfRun
    {
        $storedStatusesByDescribedDestination = $this->findAll();

        $statusesByDescribedDestination = [];
        foreach ($configuredDestinations as $configuredDestination) {
            $describedDestination = $configuredDestination->describe();
            $statusesByDescribedDestination[$describedDestination] = $storedStatusesByDescribedDestination[$describedDestination]
                ?? $this->carryOverStoredEmailStatus($configuredDestination, $storedStatusesByDescribedDestination);
        }

        return new BackupDestinationStatusesOfRun($this, $statusesByDescribedDestination);
    }

    /**
     * Replaces the whole file.
     * Call it while holding the destination synchronization lock: two runs saving at once would lose one status.
     *
     * @param array<string, BackupDestinationStatus> $statusesByDescribedDestination keyed by BackupDestination::describe()
     *
     * @throws IOException
     */
    public function saveAll(array $statusesByDescribedDestination): void
    {
        $storedEntries = array_map($this->buildStoredValues(...), $statusesByDescribedDestination);

        $this->dataDirectoryJsonFile->write($this->getStatusFilePath(), $storedEntries, JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT);
    }

    /**
     * There is at most one e-mail destination, so the stored e-mail entry, whatever its recipients, belongs to the configured one.
     *
     * @param array<string, BackupDestinationStatus> $storedStatusesByDescribedDestination
     */
    private function carryOverStoredEmailStatus(BackupDestination $configuredDestination, array $storedStatusesByDescribedDestination): ?BackupDestinationStatus
    {
        $recipientAddresses = match ($configuredDestination->type) {
            BackupDestinationType::Email => $configuredDestination->getEmailRecipientAddresses(),
            BackupDestinationType::Sftp,
            BackupDestinationType::S3 => null,
        };
        if (null === $recipientAddresses) {
            return null;
        }

        foreach ($storedStatusesByDescribedDestination as $describedDestination => $storedStatus) {
            if (str_starts_with($describedDestination, BackupDestination::buildDescribedDestinationPrefix(BackupDestinationType::Email))) {
                return $storedStatus->carriedOverToRecipients($recipientAddresses);
            }
        }

        return null;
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
    private function buildStatusFromStoredValues(string $describedDestination, array $storedValues): ?BackupDestinationStatus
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

        $emailRecipientStatuses = $this->parseStoredRecipientStatuses($describedDestination, $storedValues);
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
     * An entry written before the recipients were tracked one by one holds the id of the last snapshot sent to all of them: every recipient of its key receives it.
     *
     * @param array<mixed> $storedValues
     *
     * @return array<string, EmailRecipientDeliveryStatus>|null null when the stored recipients cannot be read back
     */
    private function parseStoredRecipientStatuses(string $describedDestination, array $storedValues): ?array
    {
        if (!array_key_exists('recipients', $storedValues)) {
            return $this->seedRecipientStatusesFromLegacyBackupId($describedDestination, $storedValues);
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
     * @param array<mixed> $storedValues
     *
     * @return array<string, EmailRecipientDeliveryStatus>|null
     */
    private function seedRecipientStatusesFromLegacyBackupId(string $describedDestination, array $storedValues): ?array
    {
        $lastSentBackupId = $this->parseOptionalStoredBackupId($storedValues['lastSentBackupId'] ?? null);
        if (false === $lastSentBackupId) {
            return null;
        }

        $emailDescribedDestinationPrefix = BackupDestination::buildDescribedDestinationPrefix(BackupDestinationType::Email);
        $isEmailDestination = str_starts_with($describedDestination, $emailDescribedDestinationPrefix);
        if (null === $lastSentBackupId || !$isEmailDestination) {
            return [];
        }

        $recipientAddresses = explode(',', substr($describedDestination, strlen($emailDescribedDestinationPrefix)));

        $emailRecipientStatuses = [];
        foreach ($recipientAddresses as $recipientAddress) {
            $emailRecipientStatuses[$recipientAddress] = new EmailRecipientDeliveryStatus($lastSentBackupId, null, null);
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
