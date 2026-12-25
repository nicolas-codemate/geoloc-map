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
            ['sftp', 's3', 'email'],
            array_map(static fn (BackupDestinationType $destinationType): string => $destinationType->value, BackupDestinationType::cases()),
        );
    }

    public function testEveryCaseHasADistinctFrenchLabel(): void
    {
        $labels = array_map(static fn (BackupDestinationType $destinationType): string => $destinationType->getFrenchLabel(), BackupDestinationType::cases());

        $this->assertSame(['SFTP', 'Stockage S3', 'E-mail'], $labels);
    }

    public function testTestButtonLabelNamesTheTestEmailOnlyForTheEmailType(): void
    {
        $labels = array_map(static fn (BackupDestinationType $destinationType): string => $destinationType->getTestButtonFrenchLabel(), BackupDestinationType::cases());

        $this->assertSame(['Tester la destination', 'Tester la destination', 'Envoyer un e-mail de test'], $labels);
    }

    public function testOnlyTheTypesOfGeolocBackupDestinationsAreConfiguredByUrl(): void
    {
        $typesConfiguredByUrl = array_values(array_filter(BackupDestinationType::cases(), static fn (BackupDestinationType $destinationType): bool => $destinationType->isConfiguredByUrl()));

        $this->assertSame([BackupDestinationType::Sftp, BackupDestinationType::S3], $typesConfiguredByUrl);
    }
}
