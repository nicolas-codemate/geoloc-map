<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\ConfigurationBackupReason;
use PHPUnit\Framework\TestCase;

class ConfigurationBackupReasonTest extends TestCase
{
    public function testCasesUseTheirFileNameValues(): void
    {
        $this->assertSame(
            ['modification', 'import', 'before-import', 'before-deletion', 'before-restore', 'restore', 'manual', 'initial', 'scheduled'],
            array_map(static fn (ConfigurationBackupReason $reason): string => $reason->value, ConfigurationBackupReason::cases()),
        );
    }

    public function testEveryCaseHasADistinctFrenchLabel(): void
    {
        $labels = array_map(static fn (ConfigurationBackupReason $reason): string => $reason->getFrenchLabel(), ConfigurationBackupReason::cases());

        $this->assertSame(['Modification', 'Import', 'Avant import', 'Avant suppression', 'Avant restauration', 'Restauration', 'Manuel', 'Initial', 'Planifiée'], $labels);
    }

    public function testOnlyTheBackupsBeforeAChangeLeaveTheRotationToTheRecordingAfterIt(): void
    {
        $backupsBeforeAChange = [ConfigurationBackupReason::BeforeImport, ConfigurationBackupReason::BeforeDeletion, ConfigurationBackupReason::BeforeRestore];

        foreach (ConfigurationBackupReason::cases() as $reason) {
            $this->assertSame(!in_array($reason, $backupsBeforeAChange, true), $reason->deletesBackupsBeyondTheRetention(), $reason->name);
        }
    }
}
