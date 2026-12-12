<?php

declare(strict_types=1);

namespace App\Enum;

enum PendingConfigurationPurpose
{
    case Import;
    case Restore;

    public function getSessionKey(): string
    {
        return match ($this) {
            self::Import => 'pending_configuration_import',
            self::Restore => 'pending_configuration_restore',
        };
    }

    public function getUploadPageRouteName(): string
    {
        return match ($this) {
            self::Import => 'admin_configuration',
            self::Restore => 'admin_backups',
        };
    }
}
