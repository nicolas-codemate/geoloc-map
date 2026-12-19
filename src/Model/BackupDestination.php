<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationType;
use LogicException;

final readonly class BackupDestination
{
    /**
     * @param int $position 1 for the first entry of GEOLOC_BACKUP_DESTINATIONS
     */
    public function __construct(
        public int $position,
        public BackupDestinationType $type,
        public string $displayedHost,
        public string $displayedPath,
        public SftpConnectionSettings|S3ConnectionSettings|EmailConnectionSettings $connectionSettings,
    ) {
    }

    /**
     * Type, host and path only, never a credential: sftp://backup.example.com:22/srv/geoloc or s3://s3.eu-west-3.amazonaws.com/bucket/prefix.
     */
    public function describe(): string
    {
        return self::buildDescribedDestinationPrefix($this->type) . $this->displayedHost . $this->displayedPath;
    }

    /**
     * The key of this destination in backup-destination-status.json: describe(), except for the e-mail destination, which is one entry whatever its list of recipients.
     */
    public function getStatusFileKey(): string
    {
        return match ($this->type) {
            BackupDestinationType::Sftp, BackupDestinationType::S3 => $this->describe(),
            BackupDestinationType::Email => self::buildDescribedDestinationPrefix($this->type),
        };
    }

    /**
     * The start of describe() for every destination of this type: "email://" for an e-mail destination.
     */
    private static function buildDescribedDestinationPrefix(BackupDestinationType $type): string
    {
        return $type->value . '://';
    }

    /**
     * Type, host and path only, never a credential: "SFTP – backup.example.com:22 – /srv/geoloc", or "E-mail – a@example.com, b@example.com".
     */
    public function getFrenchLabel(): string
    {
        return match ($this->type) {
            BackupDestinationType::Sftp, BackupDestinationType::S3 => sprintf('%s – %s – %s', $this->type->getFrenchLabel(), $this->displayedHost, $this->displayedPath),
            BackupDestinationType::Email => sprintf('%s – %s', $this->type->getFrenchLabel(), implode(', ', $this->getEmailRecipientAddresses())),
        };
    }

    /**
     * @return list<string> lowercased and sorted
     */
    public function getEmailRecipientAddresses(): array
    {
        if (!$this->connectionSettings instanceof EmailConnectionSettings) {
            throw new LogicException('An e-mail destination holds e-mail connection settings.');
        }

        return $this->connectionSettings->recipientAddresses;
    }

    public function getSftpConnectionSettings(): SftpConnectionSettings
    {
        if (!$this->connectionSettings instanceof SftpConnectionSettings) {
            throw new LogicException('An SFTP destination holds SFTP connection settings.');
        }

        return $this->connectionSettings;
    }

    public function getS3ConnectionSettings(): S3ConnectionSettings
    {
        if (!$this->connectionSettings instanceof S3ConnectionSettings) {
            throw new LogicException('An S3 destination holds S3 connection settings.');
        }

        return $this->connectionSettings;
    }
}
