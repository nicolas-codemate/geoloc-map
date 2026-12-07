<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ConfigurationBackupRecordingStatus;

final readonly class ConfigurationBackupRecording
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
}
