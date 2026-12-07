<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationType;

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
        public SftpConnectionSettings|S3ConnectionSettings $connectionSettings,
    ) {
    }

    /**
     * Type, host and path only, never a credential: sftp://backup.example.com:22/srv/geoloc or s3://s3.eu-west-3.amazonaws.com/bucket/prefix.
     */
    public function describe(): string
    {
        return sprintf('%s://%s%s', $this->type->value, $this->displayedHost, $this->displayedPath);
    }

    /**
     * Type, host and path only, never a credential: "SFTP – backup.example.com:22 – /srv/geoloc".
     */
    public function getFrenchLabel(): string
    {
        return sprintf('%s – %s – %s', $this->type->getFrenchLabel(), $this->displayedHost, $this->displayedPath);
    }
}
