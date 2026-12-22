<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\ConfigurationBackupRecordingStatus;
use LogicException;

final readonly class ConfigurationBackupRecordingResult
{
    /**
     * @param ConfigurationBackup|null $backup the created backup, or the newest one when it holds the same configuration
     * @param list<string> $unreadableObjectLabels e.g. carte « my_car », objet « Van »
     */
    public function __construct(
        public ConfigurationBackupRecordingStatus $status,
        public ?ConfigurationBackup $backup = null,
        public array $unreadableObjectLabels = [],
    ) {
    }

    public function getBackup(): ConfigurationBackup
    {
        return $this->backup
            ?? throw new LogicException(sprintf('A backup recording with the status %s has no backup.', $this->status->name));
    }
}
