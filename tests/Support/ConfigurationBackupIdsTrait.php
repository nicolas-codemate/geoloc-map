<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;

trait ConfigurationBackupIdsTrait
{
    /**
     * @return list<string> newest first
     */
    private function listBackupIds(ConfigurationBackupStore $store): array
    {
        return array_map(static fn (ConfigurationBackup $backup): string => $backup->id, $store->list());
    }
}
