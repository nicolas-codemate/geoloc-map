<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Service\ScheduledConfigurationBackupRun;
use App\Service\ScheduledConfigurationBackupRunStore;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class ConfigurationBackupScheduleCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use TemporarySqliteDatabaseTrait;

    private const string RUN_FILE_NAME = 'scheduled-backup-run.json';

    private string $dataDirectory;

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testDefaultSchedulePrintsTheNextRunInTheServerTimeZoneAndWritesNothing(): void
    {
        $this->useDatabaseMode();
        static::mockTime(new DateTimeImmutable('2026-12-07 10:15:00'));

        $executionResult = self::runCommand('app:backup:check-schedule');

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(
            'Scheduled backups: "0 3 * * *", next run on 08/12/2026 03:00:00 (Europe/Paris).',
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertFileDoesNotExist($this->dataDirectory . '/' . self::RUN_FILE_NAME);
    }

    public function testInvalidScheduleIsRefusedWithAnExplicitMessage(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceBackupScheduleEnvironmentValue('61 * * * *');
        self::bootKernel();

        $executionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            'GEOLOC_BACKUP_SCHEDULE is "61 * * * *": a cron expression is expected, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server). It sets when the scheduler service writes a configuration backup.',
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertFileDoesNotExist($this->dataDirectory . '/' . self::RUN_FILE_NAME);
    }

    public function testScheduleThatNeverRunsIsRefusedWithAMessageQuotingIt(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->replaceBackupScheduleEnvironmentValue('0 0 31 2 *');
        self::bootKernel();

        $executionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            'GEOLOC_BACKUP_SCHEDULE is "0 0 31 2 *": this cron expression matches no date, such as 31 February, so the scheduler service would never write a configuration backup. Give a date that exists, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server).',
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertFileDoesNotExist($this->dataDirectory . '/' . self::RUN_FILE_NAME);
    }

    public function testJsonModeIsRefusedWithoutCreatingTheDataDirectory(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('json');
        rmdir($this->dataDirectory);
        self::bootKernel();

        $executionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandFailed($executionResult);
        $this->assertStringContainsString(
            'GEOLOC_CONFIG_SOURCE is json: scheduled backups need database mode, there is no database to back up. Remove the scheduler service or switch to database mode.',
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    public function testFirstWorkerStartStoresTheNextExpectedRunAndARestartKeepsIt(): void
    {
        $this->useDatabaseMode();
        static::mockTime(new DateTimeImmutable('2026-12-07 10:15:00'));

        $firstStartExecutionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandIsSuccessful($firstStartExecutionResult);
        $storedRunAfterFirstStart = $this->getRunStore()->findLast();
        $this->assertNotNull($storedRunAfterFirstStart);
        $this->assertNull($storedRunAfterFirstStart->ranAt);
        $this->assertNull($storedRunAfterFirstStart->status);
        $this->assertEquals(new DateTimeImmutable('2026-12-08 03:00:00'), $storedRunAfterFirstStart->nextRunAt);
        $runFileContentsAfterFirstStart = file_get_contents($this->dataDirectory . '/' . self::RUN_FILE_NAME);

        static::mockTime(new DateTimeImmutable('2026-12-10 08:00:00'));
        $restartExecutionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandIsSuccessful($restartExecutionResult);
        $this->assertStringContainsString(
            'Scheduled backups: "0 3 * * *", next run on 11/12/2026 03:00:00 (Europe/Paris).',
            $this->flattenText($restartExecutionResult->getDisplay()),
        );
        $this->assertSame($runFileContentsAfterFirstStart, file_get_contents($this->dataDirectory . '/' . self::RUN_FILE_NAME));
    }

    public function testScheduleChangeMovesTheExpectedRunToTheNewScheduleWithoutOverdueWarning(): void
    {
        $this->useDatabaseMode();
        static::mockTime(new DateTimeImmutable('2026-12-07 10:15:00'));
        $this->assertCommandIsSuccessful(self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]));
        $runAfterFirstStart = $this->getRunStore()->findLast();
        $this->assertNotNull($runAfterFirstStart);
        $this->assertEquals(new DateTimeImmutable('2026-12-08 03:00:00'), $runAfterFirstStart->nextRunAt);

        $this->replaceBackupScheduleEnvironmentValue('0 3 * * 0');
        self::bootKernel();
        $restartTime = new DateTimeImmutable('2026-12-08 05:00:00');
        static::mockTime($restartTime);
        $restartExecutionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandIsSuccessful($restartExecutionResult);
        $this->assertStringContainsString(
            'Scheduled backups: "0 3 * * 0", next run on 13/12/2026 03:00:00 (Europe/Paris).',
            $this->flattenText($restartExecutionResult->getDisplay()),
        );
        $runAfterRestart = $this->getRunStore()->findLast();
        $this->assertNotNull($runAfterRestart);
        $this->assertEquals(new DateTimeImmutable('2026-12-13 03:00:00'), $runAfterRestart->nextRunAt);
        $this->assertSame('0 3 * * 0', $runAfterRestart->scheduleExpression);
        $this->assertFalse($runAfterRestart->isOverdue($restartTime));
    }

    public function testScheduleChangeKeepsTheDateAndResultOfTheLastRun(): void
    {
        $this->useDatabaseMode();
        $lastRanAt = new DateTimeImmutable('2026-12-07 03:00:00');
        $this->getRunStore()->save(new ScheduledConfigurationBackupRun(
            $lastRanAt,
            ConfigurationBackupRecordingStatus::Created,
            new DateTimeImmutable('2026-12-08 03:00:00'),
            '0 3 * * *',
        ));
        $this->replaceBackupScheduleEnvironmentValue('0 3 * * 0');
        self::bootKernel();
        static::mockTime(new DateTimeImmutable('2026-12-08 05:00:00'));

        $this->assertCommandIsSuccessful(self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]));

        $runAfterRestart = $this->getRunStore()->findLast();
        $this->assertNotNull($runAfterRestart);
        $this->assertEquals($lastRanAt, $runAfterRestart->ranAt);
        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $runAfterRestart->status);
        $this->assertEquals(new DateTimeImmutable('2026-12-13 03:00:00'), $runAfterRestart->nextRunAt);
        $this->assertSame('0 3 * * 0', $runAfterRestart->scheduleExpression);
    }

    public function testRunFileWithoutScheduleExpressionIsLeftAsItIsAndKeepsItsOverdueExpectedRun(): void
    {
        $this->useDatabaseMode();
        $runFileContentsWithoutScheduleExpression = '{"ranAt":"2026-12-03T02:00:00.000000Z","status":"created","nextRunAt":"2026-12-04T02:00:00.000000Z"}';
        file_put_contents($this->dataDirectory . '/' . self::RUN_FILE_NAME, $runFileContentsWithoutScheduleExpression);
        $restartTime = new DateTimeImmutable('2026-12-07 10:15:00');
        static::mockTime($restartTime);

        $this->assertCommandIsSuccessful(self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]));

        $this->assertSame($runFileContentsWithoutScheduleExpression, file_get_contents($this->dataDirectory . '/' . self::RUN_FILE_NAME));
        $runAfterStart = $this->getRunStore()->findLast();
        $this->assertNotNull($runAfterStart);
        $this->assertEquals(new DateTimeImmutable('2026-12-03 03:00:00'), $runAfterStart->ranAt);
        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $runAfterStart->status);
        $this->assertEquals(new DateTimeImmutable('2026-12-04 03:00:00'), $runAfterStart->nextRunAt);
        $this->assertNull($runAfterStart->scheduleExpression);
        $this->assertTrue($runAfterStart->isOverdue($restartTime));
    }

    public function testWorkerStartThatCannotStoreTheExpectedRunOnlyWarns(): void
    {
        $this->useDatabaseMode();
        mkdir($this->dataDirectory . '/' . self::RUN_FILE_NAME);

        $executionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(
            'The first expected run could not be stored, the "Sauvegardes" page shows the scheduled backups as not configured until the first run: Symfony\Component\Filesystem\Exception\IOException: ',
            $this->flattenText($executionResult->getDisplay()),
        );
    }

    private function useDatabaseMode(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->createDatabaseSchema(self::bootKernel());
    }

    private function getRunStore(): ScheduledConfigurationBackupRunStore
    {
        $runStore = static::getContainer()->get(ScheduledConfigurationBackupRunStore::class);
        $this->assertInstanceOf(ScheduledConfigurationBackupRunStore::class, $runStore);

        return $runStore;
    }

    /**
     * The blocks of the console style wrap long lines, which would split a sentence.
     */
    private function flattenText(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }
}
