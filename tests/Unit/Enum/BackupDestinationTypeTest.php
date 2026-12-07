<?php

declare(strict_types=1);

namespace App\Tests\Unit\Enum;

use App\Enum\BackupDestinationType;
use PHPUnit\Framework\TestCase;

class BackupDestinationTypeTest extends TestCase
{
    public function testCasesUseTheirSchemeValues(): void
    {
        $this->assertSame(
            ['sftp', 's3'],
            array_map(static fn (BackupDestinationType $destinationType): string => $destinationType->value, BackupDestinationType::cases()),
        );
    }

    public function testEveryCaseHasADistinctFrenchLabel(): void
    {
        $labels = array_map(static fn (BackupDestinationType $destinationType): string => $destinationType->getFrenchLabel(), BackupDestinationType::cases());

        $this->assertSame(['SFTP', 'Stockage S3'], $labels);
    }
}
