<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Service\ScheduledConfigurationBackupRun;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ScheduledConfigurationBackupRunTest extends TestCase
{
    private const string NEXT_RUN_AT_IN_UTC = '2026-12-08 02:00:00';

    #[DataProvider('overdueProvider')]
    public function testRunIsOverdueOnlyMoreThanOneHourAfterTheExpectedRun(string $nowInUtc, bool $expectedOverdue): void
    {
        $run = new ScheduledConfigurationBackupRun(null, null, $this->createUtcDate(self::NEXT_RUN_AT_IN_UTC), '0 3 * * *');

        $this->assertSame($expectedOverdue, $run->isOverdue($this->createUtcDate($nowInUtc)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function overdueProvider(): iterable
    {
        yield 'before the expected run' => ['2026-12-08 01:00:00', false];
        yield 'at the expected run' => ['2026-12-08 02:00:00', false];
        yield 'exactly one hour after' => ['2026-12-08 03:00:00', false];
        yield 'one second more than one hour after' => ['2026-12-08 03:00:01', true];
        yield 'one day after' => ['2026-12-09 02:00:00', true];
    }

    public function testDatesAreFormattedInTheGivenTimeZone(): void
    {
        $run = new ScheduledConfigurationBackupRun(
            $this->createUtcDate('2026-12-07 02:00:00'),
            ConfigurationBackupRecordingStatus::Created,
            $this->createUtcDate(self::NEXT_RUN_AT_IN_UTC),
            '0 3 * * *',
        );

        $parisTimeZone = new DateTimeZone('Europe/Paris');
        $this->assertSame('07/12/2026 03:00:00', $run->formatRanAt($parisTimeZone));
        $this->assertSame('08/12/2026 03:00:00', $run->formatNextRunAt($parisTimeZone));
    }

    #[DataProvider('frenchResultLabelProvider')]
    public function testEachResultHasItsFrenchLabel(ConfigurationBackupRecordingStatus $status, string $expectedLabel): void
    {
        $run = new ScheduledConfigurationBackupRun($this->createUtcDate('2026-12-07 02:00:00'), $status, $this->createUtcDate(self::NEXT_RUN_AT_IN_UTC), '0 3 * * *');

        $this->assertSame($expectedLabel, $run->getFrenchResultLabel());
    }

    /**
     * @return iterable<string, array{ConfigurationBackupRecordingStatus, string}>
     */
    public static function frenchResultLabelProvider(): iterable
    {
        yield 'created' => [ConfigurationBackupRecordingStatus::Created, 'sauvegarde créée'];
        yield 'identical' => [ConfigurationBackupRecordingStatus::IdenticalToNewest, 'configuration identique à la dernière sauvegarde, aucun fichier créé'];
        yield 'empty' => [ConfigurationBackupRecordingStatus::EmptyConfiguration, 'aucune carte, aucun fichier créé'];
        yield 'unreadable' => [ConfigurationBackupRecordingStatus::UnreadableConfiguration, 'échec, des objets ne peuvent pas être déchiffrés'];
        yield 'failed' => [ConfigurationBackupRecordingStatus::Failed, "échec, l'erreur est journalisée"];
    }

    public function testRunNotRunYetHasNoRunDateNorResult(): void
    {
        $run = new ScheduledConfigurationBackupRun(null, null, $this->createUtcDate(self::NEXT_RUN_AT_IN_UTC), '0 3 * * *');

        $this->expectException(LogicException::class);

        $run->getFrenchResultLabel();
    }

    public function testRunNotRunYetCannotFormatItsRunDate(): void
    {
        $run = new ScheduledConfigurationBackupRun(null, null, $this->createUtcDate(self::NEXT_RUN_AT_IN_UTC), '0 3 * * *');

        $this->expectException(LogicException::class);

        $run->formatRanAt(new DateTimeZone('Europe/Paris'));
    }

    public function testDateWithoutResultIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ScheduledConfigurationBackupRun($this->createUtcDate('2026-12-07 02:00:00'), null, $this->createUtcDate(self::NEXT_RUN_AT_IN_UTC), '0 3 * * *');
    }

    public function testResultWithoutDateIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ScheduledConfigurationBackupRun(null, ConfigurationBackupRecordingStatus::Created, $this->createUtcDate(self::NEXT_RUN_AT_IN_UTC), '0 3 * * *');
    }

    private function createUtcDate(string $dateInUtc): DateTimeImmutable
    {
        return new DateTimeImmutable($dateInUtc, new DateTimeZone('UTC'));
    }
}
