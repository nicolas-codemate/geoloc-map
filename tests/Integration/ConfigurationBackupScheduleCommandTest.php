<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Model\ScheduledConfigurationBackupRun;
use App\Service\DataDirectoryJsonFile;
use App\Service\DataDirectoryLock;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Service\ScheduledConfigurationBackupRunStore;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;

class ConfigurationBackupScheduleCommandTest extends KernelTestCase
{
    use BackupsDirectoryLockHolderTrait;
    use ClockSensitiveTrait;
    use TemporarySqliteDatabaseTrait;

    private const string RUN_FILE_NAME = 'scheduled-backup-run.json';

    private const string LOCK_NAME = 'scheduled-backup-run';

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
        $this->assertSame('', $executionResult->getOutput());
        $this->assertSame(
            'GEOLOC_BACKUP_SCHEDULE is "61 * * * *": a cron expression is expected, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server). It sets when the scheduler service writes a configuration backup.' . "\n",
            $executionResult->getErrorOutput(),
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
        $this->assertSame('', $executionResult->getOutput());
        $this->assertSame(
            'GEOLOC_BACKUP_SCHEDULE is "0 0 31 2 *": this cron expression matches no date, such as 31 February, so the scheduler service would never write a configuration backup. Give a date that exists, such as "0 3 * * *" (default, every day at 03:00 in the time zone of the server).' . "\n",
            $executionResult->getErrorOutput(),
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
        $this->assertSame('', $executionResult->getOutput());
        $this->assertSame(
            'GEOLOC_CONFIG_STORAGE is json: scheduled backups need database mode, there is no database to back up. Remove the scheduler service or switch to database mode.' . "\n",
            $executionResult->getErrorOutput(),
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

    public function testWorkerStartThatCannotStoreTheExpectedRunOnlyWarns(): void
    {
        $this->useDatabaseMode();
        mkdir($this->dataDirectory . '/' . self::RUN_FILE_NAME);

        $executionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(
            'The first expected run could not be stored, the "Sauvegardes" page shows the scheduled backups as not configured until the first run: Symfony\Component\Filesystem\Exception\IOException',
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertDisplayNamesNeitherTheDataDirectoryNorAnExceptionMessage($executionResult->getDisplay());
    }

    public function testWorkerStartThatCannotReplaceTheStoredRunOnlyWarnsAndKeepsIt(): void
    {
        $this->useDatabaseMode();
        $runFilePath = $this->dataDirectory . '/' . self::RUN_FILE_NAME;
        $storedRunFileContents = '{"ranAt":"2026-12-03T02:00:00.000000Z","status":"created","nextRunAt":"2026-12-06T02:00:00.000000Z","scheduleExpression":"0 3 * * 0"}';
        file_put_contents($runFilePath, $storedRunFileContents);
        static::getContainer()->set(ScheduledConfigurationBackupRunStore::class, $this->buildRunStoreWhoseWritesFail());
        static::mockTime(new DateTimeImmutable('2026-12-07 10:15:00'));

        $executionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(
            'The expected run of the new schedule could not be stored, the "Sauvegardes" page keeps the date of the previous schedule until the next run: Symfony\Component\Filesystem\Exception\IOException',
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertDisplayNamesNeitherTheDataDirectoryNorAnExceptionMessage($executionResult->getDisplay());
        $this->assertSame($storedRunFileContents, file_get_contents($runFilePath));
    }

    public function testWorkerStartOnAMissingDataDirectoryOnlyWarnsAndCreatesNothing(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        rmdir($this->dataDirectory);
        self::bootKernel();

        $executionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);

        $this->assertCommandIsSuccessful($executionResult);
        $this->assertStringContainsString(
            'The first expected run could not be stored, the "Sauvegardes" page shows the scheduled backups as not configured until the first run: Symfony\Component\Filesystem\Exception\IOException',
            $this->flattenText($executionResult->getDisplay()),
        );
        $this->assertDisplayNamesNeitherTheDataDirectoryNorAnExceptionMessage($executionResult->getDisplay());
        $this->assertDirectoryDoesNotExist($this->dataDirectory);
    }

    #[Group('slow')]
    public function testRestartWithTheSameScheduleWhileAnotherProcessHoldsTheRunLockNeitherWaitsNorWarns(): void
    {
        $this->useDatabaseMode();
        static::mockTime(new DateTimeImmutable('2026-12-07 10:15:00'));
        $this->assertCommandIsSuccessful(self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]));
        $runFileContentsAfterFirstStart = file_get_contents($this->dataDirectory . '/' . self::RUN_FILE_NAME);
        $restartTime = new DateTimeImmutable('2026-12-10 08:00:00');
        $clock = static::mockTime($restartTime);
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->dataDirectory, self::LOCK_NAME);

        try {
            $restartExecutionResult = self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]);
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertCommandIsSuccessful($restartExecutionResult);
        $this->assertSame(
            'Scheduled backups: "0 3 * * *", next run on 11/12/2026 03:00:00 (Europe/Paris).',
            trim($this->flattenText($restartExecutionResult->getDisplay())),
        );
        $this->assertSame($runFileContentsAfterFirstStart, file_get_contents($this->dataDirectory . '/' . self::RUN_FILE_NAME));
        $this->assertEquals($restartTime, $clock->now());
    }

    public function testScheduleChangeReadsAndReplacesTheStoredRunUnderTheLockSoARunStoredMeanwhileIsKept(): void
    {
        $this->useDatabaseMode();
        $runFilePath = $this->dataDirectory . '/' . self::RUN_FILE_NAME;
        file_put_contents($runFilePath, '{"ranAt":"2026-12-03T02:00:00.000000Z","status":"created","nextRunAt":"2026-12-06T02:00:00.000000Z","scheduleExpression":"0 3 * * 0"}');
        $storeOfTheSchedulerOfThePreviousSchedule = $this->buildRunStore(new Filesystem());
        $runOfTheSchedulerOfThePreviousSchedule = new ScheduledConfigurationBackupRun(
            new DateTimeImmutable('2026-12-07 02:00:00', new DateTimeZone('UTC')),
            ConfigurationBackupRecordingStatus::Failed,
            new DateTimeImmutable('2026-12-13 02:00:00', new DateTimeZone('UTC')),
            '0 3 * * 0',
        );
        $outcomesOfTheSavesTriedAfterEachRead = [];
        $saveRunOfThePreviousSchedule = static function () use ($storeOfTheSchedulerOfThePreviousSchedule, $runOfTheSchedulerOfThePreviousSchedule, &$outcomesOfTheSavesTriedAfterEachRead): void {
            try {
                $storeOfTheSchedulerOfThePreviousSchedule->save($runOfTheSchedulerOfThePreviousSchedule);
                $outcomesOfTheSavesTriedAfterEachRead[] = 'stored';
            } catch (LockConflictedException) {
                $outcomesOfTheSavesTriedAfterEachRead[] = 'refused';
            }
        };
        $filesystemThatLetsAnotherWriterSaveAfterEachRead = new class ($saveRunOfThePreviousSchedule) extends Filesystem {
            /**
             * @param Closure(): void $runAfterEachRead
             */
            public function __construct(private readonly Closure $runAfterEachRead)
            {
            }

            public function readFile(string $filename): string
            {
                $fileContents = parent::readFile($filename);
                ($this->runAfterEachRead)();

                return $fileContents;
            }
        };
        static::getContainer()->set(ScheduledConfigurationBackupRunStore::class, $this->buildRunStore($filesystemThatLetsAnotherWriterSaveAfterEachRead));
        static::mockTime(new DateTimeImmutable('2026-12-07 10:15:00'));

        $this->assertCommandIsSuccessful(self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]));

        // The first read, without the lock, only tells that the schedule changed: the read that builds the replacement holds the lock.
        $this->assertSame(['stored', 'refused'], $outcomesOfTheSavesTriedAfterEachRead);
        $this->assertSame(
            '{"ranAt":"2026-12-07T02:00:00.000000Z","status":"failed","nextRunAt":"2026-12-08T02:00:00.000000Z","scheduleExpression":"0 3 * * *"}',
            file_get_contents($runFilePath),
        );
    }

    public function testScheduleChangeKeepsTheExpectedRunThatAnotherStartOfTheSameScheduleStoredMeanwhile(): void
    {
        $this->useDatabaseMode();
        $runFilePath = $this->dataDirectory . '/' . self::RUN_FILE_NAME;
        file_put_contents($runFilePath, '{"ranAt":"2026-12-03T02:00:00.000000Z","status":"created","nextRunAt":"2026-12-06T02:00:00.000000Z","scheduleExpression":"0 3 * * 0"}');
        $storeOfAnotherStartOfTheSameSchedule = $this->buildRunStore(new Filesystem());
        $expectedRunStoredByTheOtherStart = new ScheduledConfigurationBackupRun(
            new DateTimeImmutable('2026-12-03 02:00:00', new DateTimeZone('UTC')),
            ConfigurationBackupRecordingStatus::Created,
            new DateTimeImmutable('2026-12-08 02:00:00', new DateTimeZone('UTC')),
            '0 3 * * *',
        );
        $outcomesOfTheSavesTriedAfterEachRead = [];
        $saveExpectedRunOfTheOtherStart = static function () use ($storeOfAnotherStartOfTheSameSchedule, $expectedRunStoredByTheOtherStart, &$outcomesOfTheSavesTriedAfterEachRead): void {
            try {
                $storeOfAnotherStartOfTheSameSchedule->save($expectedRunStoredByTheOtherStart);
                $outcomesOfTheSavesTriedAfterEachRead[] = 'stored';
            } catch (LockConflictedException) {
                $outcomesOfTheSavesTriedAfterEachRead[] = 'refused';
            }
        };
        $filesystemThatLetsAnotherWriterSaveAfterEachRead = new class ($saveExpectedRunOfTheOtherStart) extends Filesystem {
            /**
             * @param Closure(): void $runAfterEachRead
             */
            public function __construct(private readonly Closure $runAfterEachRead)
            {
            }

            public function readFile(string $filename): string
            {
                $fileContents = parent::readFile($filename);
                ($this->runAfterEachRead)();

                return $fileContents;
            }
        };
        static::getContainer()->set(ScheduledConfigurationBackupRunStore::class, $this->buildRunStore($filesystemThatLetsAnotherWriterSaveAfterEachRead));
        // The run of 08/12/2026 03:00 was missed: the expected run of the other start keeps it overdue.
        static::mockTime(new DateTimeImmutable('2026-12-08 10:15:00'));

        $this->assertCommandIsSuccessful(self::runCommand('app:backup:check-schedule', ['--record-worker-start' => true]));

        $this->assertSame(['stored', 'refused'], $outcomesOfTheSavesTriedAfterEachRead);
        $this->assertSame(
            '{"ranAt":"2026-12-03T02:00:00.000000Z","status":"created","nextRunAt":"2026-12-08T02:00:00.000000Z","scheduleExpression":"0 3 * * *"}',
            file_get_contents($runFilePath),
        );
    }

    private function assertDisplayNamesNeitherTheDataDirectoryNorAnExceptionMessage(string $display): void
    {
        $displayWithoutWhitespace = (string) preg_replace('/\s+/', '', $display);

        $this->assertStringNotContainsString((string) preg_replace('/\s+/', '', $this->dataDirectory), $displayWithoutWhitespace);
        $this->assertStringNotContainsString('Diskfull', $displayWithoutWhitespace);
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

    private function buildRunStore(Filesystem $filesystemUsedToRead): ScheduledConfigurationBackupRunStore
    {
        $dataDirectory = $this->dataDirectory;
        $geolocDataDirectoryProvider = static fn (): GeolocDataDirectory => new GeolocDataDirectory($dataDirectory);

        return new ScheduledConfigurationBackupRunStore(
            new DataDirectoryJsonFile($filesystemUsedToRead, new OwnerOnlyFileWriter(new Filesystem())),
            new DataDirectoryLock(new MockClock('2026-12-07 09:15:00', 'UTC'), $geolocDataDirectoryProvider),
            $geolocDataDirectoryProvider,
        );
    }

    private function buildRunStoreWhoseWritesFail(): ScheduledConfigurationBackupRunStore
    {
        $filesystemWhoseWritesFail = new class extends Filesystem {
            public function dumpFile(string $filename, $content): void
            {
                throw new IOException('Disk full', path: $filename);
            }
        };
        $dataDirectory = $this->dataDirectory;
        $geolocDataDirectoryProvider = static fn (): GeolocDataDirectory => new GeolocDataDirectory($dataDirectory);

        return new ScheduledConfigurationBackupRunStore(
            new DataDirectoryJsonFile(new Filesystem(), new OwnerOnlyFileWriter($filesystemWhoseWritesFail)),
            new DataDirectoryLock(new MockClock(), $geolocDataDirectoryProvider),
            $geolocDataDirectoryProvider,
        );
    }

    /**
     * The blocks of the console style wrap long lines, which would split a sentence.
     */
    private function flattenText(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }
}
