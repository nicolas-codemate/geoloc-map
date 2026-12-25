<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\ConfigurationBackupRecordingStatus;
use PHPUnit\Framework\TestCase;

class ConfigurationBackupRecordingStatusTest extends TestCase
{
    public function testOnlyARecordingThatLeavesTheConfigurationWithoutBackupHasFailed(): void
    {
        $failedStatuses = array_values(array_filter(
            ConfigurationBackupRecordingStatus::cases(),
            static fn (ConfigurationBackupRecordingStatus $status): bool => $status->hasFailed(),
        ));

        $this->assertSame(
            [ConfigurationBackupRecordingStatus::UnreadableConfiguration, ConfigurationBackupRecordingStatus::Failed],
            $failedStatuses,
        );
    }
}
