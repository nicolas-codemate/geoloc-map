<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupRecordingStatus;
use App\Model\ScheduledConfigurationBackupRun;
use App\Service\DataDirectoryJsonFile;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Service\ScheduledConfigurationBackupRunStore;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;

class ScheduledConfigurationBackupRunStoreTest extends KernelTestCase
{
    use BackupsDirectoryLockHolderTrait;
    use TemporarySqliteDatabaseTrait;

    private const string RUN_FILE_NAME = 'scheduled-backup-run.json';

    private const string LOCK_NAME = 'scheduled-backup-run';

    private string $dataDirectory;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testSavedRunIsFoundWithItsDatesInUtcToTheMicrosecondAndItsResult(): void
    {
        $store = $this->createStore();

        $store->save(new ScheduledConfigurationBackupRun(
            new DateTimeImmutable('2026-12-07 03:00:00.123456', new DateTimeZone('Europe/Paris')),
            ConfigurationBackupRecordingStatus::Created,
            new DateTimeImmutable('2026-12-08 03:00:00', new DateTimeZone('Europe/Paris')),
            '0 3 * * *',
        ));

        $foundRun = $store->findLast();
        $this->assertNotNull($foundRun);
        $this->assertNotNull($foundRun->ranAt);
        $this->assertSame('2026-12-07T02:00:00.123456+00:00', $foundRun->ranAt->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame(ConfigurationBackupRecordingStatus::Created, $foundRun->status);
        $this->assertSame('2026-12-08T02:00:00.000000+00:00', $foundRun->nextRunAt->format('Y-m-d\TH:i:s.uP'));
    }

    public function testRunFileHoldsTheDocumentedJson(): void
    {
        $this->createStore()->save(new ScheduledConfigurationBackupRun(
            new DateTimeImmutable('2026-12-07 02:00:00', new DateTimeZone('UTC')),
            ConfigurationBackupRecordingStatus::IdenticalToNewest,
            new DateTimeImmutable('2026-12-08 02:00:00', new DateTimeZone('UTC')),
            '0 3 * * *',
        ));

        $this->assertSame(
            '{"ranAt":"2026-12-07T02:00:00.000000Z","status":"identical-to-newest","nextRunAt":"2026-12-08T02:00:00.000000Z","scheduleExpression":"0 3 * * *"}',
            file_get_contents($this->runFilePath()),
        );
    }

    public function testSavedScheduleExpressionIsFound(): void
    {
        $store = $this->createStore();

        $store->save($this->buildRun(ConfigurationBackupRecordingStatus::Created));

        $foundRun = $store->findLast();
        $this->assertNotNull($foundRun);
        $this->assertSame('0 3 * * *', $foundRun->scheduleExpression);
    }

    public function testRunFileWithoutScheduleExpressionIsNotFound(): void
    {
        file_put_contents($this->runFilePath(), '{"ranAt":"2026-12-07T02:00:00.000000Z","status":"created","nextRunAt":"2026-12-08T02:00:00.000000Z"}');

        $this->assertNull($this->createStore()->findLast());
    }

    public function testRunFileWithAScheduleExpressionThatIsNotAStringIsNotFound(): void
    {
        file_put_contents($this->runFilePath(), '{"ranAt":"2026-12-07T02:00:00.000000Z","status":"created","nextRunAt":"2026-12-08T02:00:00.000000Z","scheduleExpression":null}');

        $this->assertNull($this->createStore()->findLast());
    }

    public function testStartedRunWithoutAnyRunYetIsFound(): void
    {
        $store = $this->createStore();

        $store->save(new ScheduledConfigurationBackupRun(null, null, new DateTimeImmutable('2026-12-08 02:00:00', new DateTimeZone('UTC')), '0 3 * * *'));

        $foundRun = $store->findLast();
        $this->assertNotNull($foundRun);
        $this->assertNull($foundRun->ranAt);
        $this->assertNull($foundRun->status);
        $this->assertSame('2026-12-08T02:00:00.000000+00:00', $foundRun->nextRunAt->format('Y-m-d\TH:i:s.uP'));
    }

    public function testNoStoredRunIsFoundAsNothing(): void
    {
        $this->assertNull($this->createStore()->findLast());
    }

    public function testRunFileIsReadableByItsOwnerOnlyAndNoTemporaryFileIsLeft(): void
    {
        $this->createStore()->save($this->buildRun(ConfigurationBackupRecordingStatus::Created));

        $this->assertSame(0o600, fileperms($this->runFilePath()) & 0o777);
        $this->assertSame([], glob($this->dataDirectory . '/.scheduled-backup-run.json.tmp-*'));
    }

    public function testSecondSaveReplacesTheFirst(): void
    {
        $store = $this->createStore();
        $store->save($this->buildRun(ConfigurationBackupRecordingStatus::Created));

        $store->save(new ScheduledConfigurationBackupRun(
            new DateTimeImmutable('2026-12-08 02:00:00', new DateTimeZone('UTC')),
            ConfigurationBackupRecordingStatus::Failed,
            new DateTimeImmutable('2026-12-09 02:00:00', new DateTimeZone('UTC')),
            '0 3 * * *',
        ));

        $foundRun = $store->findLast();
        $this->assertNotNull($foundRun);
        $this->assertSame(ConfigurationBackupRecordingStatus::Failed, $foundRun->status);
        $this->assertNotNull($foundRun->ranAt);
        $this->assertSame('2026-12-08T02:00:00.000000+00:00', $foundRun->ranAt->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame(0o600, fileperms($this->runFilePath()) & 0o777);
    }

    public function testFailedSaveLeavesNoTemporaryFileAndKeepsTheRunFilePathUntouched(): void
    {
        mkdir($this->runFilePath());

        try {
            $this->createStore()->save($this->buildRun(ConfigurationBackupRecordingStatus::Created));
            $this->fail('A run file path that is a directory must refuse the save.');
        } catch (IOException) {
        }

        $this->assertDirectoryExists($this->runFilePath());
        $this->assertSame([], glob($this->dataDirectory . '/.scheduled-backup-run.json.tmp-*'));
        $this->assertNull($this->createStore()->findLast());
    }

    public function testReplacementIsBuiltFromTheStoredRunAndWritten(): void
    {
        $store = $this->createStore();
        $store->save($this->buildRun(ConfigurationBackupRecordingStatus::Created));
        $runGivenToTheClosure = null;

        $store->replaceLastRun(function (?ScheduledConfigurationBackupRun $lastRun) use (&$runGivenToTheClosure): ScheduledConfigurationBackupRun {
            $runGivenToTheClosure = $lastRun;

            return $this->buildRun(ConfigurationBackupRecordingStatus::Failed);
        });

        $this->assertEquals($this->buildRun(ConfigurationBackupRecordingStatus::Created), $runGivenToTheClosure);
        $this->assertEquals($this->buildRun(ConfigurationBackupRecordingStatus::Failed), $store->findLast());
    }

    public function testStoredRunStaysWhenTheClosureReplacesNothing(): void
    {
        $store = $this->createStore();
        $store->save($this->buildRun(ConfigurationBackupRecordingStatus::Created));

        $store->replaceLastRun(static fn (?ScheduledConfigurationBackupRun $lastRun): ?ScheduledConfigurationBackupRun => null);

        $this->assertEquals($this->buildRun(ConfigurationBackupRecordingStatus::Created), $store->findLast());
    }

    #[Group('slow')]
    public function testSaveGivesUpAfterFiveSecondsWhileAnotherProcessHoldsTheLock(): void
    {
        $clock = new MockClock('2026-12-07 09:00:00', 'UTC');
        $dataDirectory = $this->dataDirectory;
        $store = new ScheduledConfigurationBackupRunStore(
            new DataDirectoryJsonFile(new Filesystem(), new OwnerOnlyFileWriter(new Filesystem())),
            $clock,
            static fn (): GeolocDataDirectory => new GeolocDataDirectory($dataDirectory),
        );
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->dataDirectory, self::LOCK_NAME);
        $startedAt = $clock->now();

        try {
            $store->save($this->buildRun(ConfigurationBackupRecordingStatus::Created));
            $this->fail('The lock held by another process was not reported.');
        } catch (LockConflictedException $exception) {
            $this->assertStringNotContainsString($this->dataDirectory, $exception->getMessage());
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertFileDoesNotExist($this->runFilePath());
        $this->assertSame(5, $clock->now()->getTimestamp() - $startedAt->getTimestamp());
    }

    #[DataProvider('unreadableRunFileContentsProvider')]
    public function testUnreadableRunFileIsFoundAsNothing(string $runFileContents): void
    {
        file_put_contents($this->runFilePath(), $runFileContents);

        $this->assertNull($this->createStore()->findLast());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableRunFileContentsProvider(): iterable
    {
        $nextRunAt = '"nextRunAt":"2026-12-08T02:00:00.000000Z"';

        yield 'empty file' => [''];
        yield 'not json' => ['not json'];
        yield 'json string' => ['"created"'];
        yield 'json null' => ['null'];
        yield 'missing ranAt' => ['{"status":"created",' . $nextRunAt . '}'];
        yield 'missing status' => ['{"ranAt":"2026-12-07T02:00:00.000000Z",' . $nextRunAt . '}'];
        yield 'missing nextRunAt' => ['{"ranAt":"2026-12-07T02:00:00.000000Z","status":"created"}'];
        yield 'null nextRunAt' => ['{"ranAt":null,"status":null,"nextRunAt":null}'];
        yield 'unknown status' => ['{"ranAt":"2026-12-07T02:00:00.000000Z","status":"skipped",' . $nextRunAt . '}'];
        yield 'status as a number' => ['{"ranAt":"2026-12-07T02:00:00.000000Z","status":1,' . $nextRunAt . '}'];
        yield 'date without status' => ['{"ranAt":"2026-12-07T02:00:00.000000Z","status":null,' . $nextRunAt . '}'];
        yield 'status without date' => ['{"ranAt":null,"status":"created",' . $nextRunAt . '}'];
        yield 'date in another format' => ['{"ranAt":"2026-12-07 02:00:00","status":"created",' . $nextRunAt . '}'];
        yield 'date that does not exist' => ['{"ranAt":"2026-13-07T02:00:00.000000Z","status":"created",' . $nextRunAt . '}'];
        yield 'next run date as a number' => ['{"ranAt":null,"status":null,"nextRunAt":1765159200}'];
        yield 'next run date that does not exist' => ['{"ranAt":null,"status":null,"nextRunAt":"2026-02-30T02:00:00.000000Z"}'];
    }

    private function createStore(): ScheduledConfigurationBackupRunStore
    {
        $store = static::getContainer()->get(ScheduledConfigurationBackupRunStore::class);
        $this->assertInstanceOf(ScheduledConfigurationBackupRunStore::class, $store);

        return $store;
    }

    private function buildRun(ConfigurationBackupRecordingStatus $status): ScheduledConfigurationBackupRun
    {
        return new ScheduledConfigurationBackupRun(
            new DateTimeImmutable('2026-12-07 02:00:00', new DateTimeZone('UTC')),
            $status,
            new DateTimeImmutable('2026-12-08 02:00:00', new DateTimeZone('UTC')),
            '0 3 * * *',
        );
    }

    private function runFilePath(): string
    {
        return $this->dataDirectory . '/' . self::RUN_FILE_NAME;
    }
}
