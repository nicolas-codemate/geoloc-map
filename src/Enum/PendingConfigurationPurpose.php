<?php

declare(strict_types=1);

namespace App\Enum;

enum PendingConfigurationPurpose: string
{
    case Import = 'import';
    case Restore = 'restore';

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

    public function getPreviewRouteName(): string
    {
        return match ($this) {
            self::Import => 'admin_configuration_import_preview',
            self::Restore => 'admin_backup_restore_from_file_preview',
        };
    }

    public function getConfirmationTokenId(): string
    {
        return match ($this) {
            self::Import => 'confirm-configuration-import',
            self::Restore => 'confirm-file-restore',
        };
    }

    public function getCancellationTokenId(): string
    {
        return match ($this) {
            self::Import => 'cancel-configuration-import',
            self::Restore => 'cancel-file-restore',
        };
    }
}
