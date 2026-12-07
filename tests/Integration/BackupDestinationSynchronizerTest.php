<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\ConfigurationBackupReason;
use App\Model\BackupDestinationStatus;
use App\Model\BackupDestinationSynchronizationOutcome;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\BackupDestinationStatusStore;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfiguredBackupDestinations;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\ConfiguredBackupEmailDestinationBuilder;
use App\Tests\Support\DestinationSynchronizationLockHolderTrait;
use App\Tests\Support\FilesystemWithUnreadableFiles;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem as FlysystemFilesystem;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;

class BackupDestinationSynchronizerTest extends KernelTestCase
{
    use DestinationSynchronizationLockHolderTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SFTP_USER_NAME = 'geoloc-sftp-user';
    private const string SFTP_PASSWORD = 'Sftp-Password-Secret-4f2a';
    private const string S3_ACCESS_KEY_ID = 'AKIASYNCHRONIZERTEST';
    private const string S3_SECRET_ACCESS_KEY = 'S3-Secret-Access-Key-9b7c';

    private const string SFTP_DESTINATION_DSN = 'sftp://' . self::SFTP_USER_NAME . ':' . self::SFTP_PASSWORD . '@backup.example.com/srv/geoloc';
    private const string S3_DESTINATION_DSN = 's3://' . self::S3_ACCESS_KEY_ID . ':' . self::S3_SECRET_ACCESS_KEY . '@geoloc-backups/production?region=eu-west-3';
    private const string BOTH_DESTINATION_DSNS = self::SFTP_DESTINATION_DSN . ' ' . self::S3_DESTINATION_DSN;

    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';
    private const string S3_DESTINATION = 's3://s3.eu-west-3.amazonaws.com/geoloc-backups/production';

    private string $dataDirectory;

    private BufferingLogger $logger;

    private MockClock $clock;

    private ConfigurationBackupStore $backupStore;

    private BackupDestinationStatusStore $statusStore;

    private InMemoryBackupDestinationFilesystemAdapterFactory $adapterFactory;

    private FilesystemWithUnreadableFiles $backupFilesystem;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        self::bootKernel();

        $this->logger = new BufferingLogger();
        $this->clock = new MockClock('2026-12-07 10:00:00', 'UTC');

        $container = static::getContainer();
        $fileEncrypter = $container->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);
        $geolocDataDirectory = $container->get(GeolocDataDirectory::class);
        $this->assertInstanceOf(GeolocDataDirectory::class, $geolocDataDirectory);
        $adapterFactory = $container->get(BackupDestinationFilesystemAdapterFactoryInterface::class);
        $this->assertInstanceOf(InMemoryBackupDestinationFilesystemAdapterFactory::class, $adapterFactory);
        $this->adapterFactory = $adapterFactory;

        $geolocDataDirectoryProvider = static fn (): GeolocDataDirectory => $geolocDataDirectory;
        $this->backupFilesystem = new FilesystemWithUnreadableFiles();
        $this->backupStore = new ConfigurationBackupStore($fileEncrypter, $this->backupFilesystem, new OwnerOnlyFileWriter(new Filesystem()), $this->clock, $geolocDataDirectoryProvider);
        $this->statusStore = new BackupDestinationStatusStore(new Filesystem(), new OwnerOnlyFileWriter(new Filesystem()), $geolocDataDirectoryProvider);
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testNoDestinationLogsNothingAndWritesNeitherStatusNorLockFile(): void
    {
        $this->writeLocalSnapshot();

        $outcomes = $this->createSynchronizer('')->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([], $outcomes);
        $this->assertSame([], $this->logger->cleanLogs());
        $this->assertFileDoesNotExist($this->dataDirectory . '/backup-destination-status.json');
        $this->assertSame([], glob($this->dataDirectory . '/backups/*backup-destination-sync*'));
    }

    public function testEachDestinationReceivesEverySnapshotWithTheSameBytes(): void
    {
        $localSnapshots = [$this->writeLocalSnapshot(), $this->writeLocalSnapshot(), $this->writeLocalSnapshot()];

        $outcomes = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals(
            [
                BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 3, 0),
                BackupDestinationSynchronizationOutcome::succeeded(self::S3_DESTINATION, 3, 0),
            ],
            $outcomes,
        );
        foreach ([self::SFTP_DESTINATION, self::S3_DESTINATION] as $describedDestination) {
            $this->assertSame($this->readLocalSnapshotContentsByFileName($localSnapshots), $this->readRemoteFileContentsByPath($describedDestination));
            $this->assertEquals($this->clock->now(), $this->findStatus($describedDestination)->lastSucceededAt);
        }
        $this->assertContains(
            'Backup destination "sftp://backup.example.com:22/srv/geoloc": 3 snapshots sent, 0 deleted by remote rotation',
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testAFailingDestinationDoesNotStopTheNextOne(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));

        $outcomes = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(BackupDestinationFailure::Unreachable, $outcomes[0]->failure);
        $this->assertNull($outcomes[1]->failure);
        $this->assertSame([$this->buildFileName($localSnapshot)], array_keys($this->readRemoteFileContentsByPath(self::S3_DESTINATION)));
        $sftpStatus = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertSame(BackupDestinationFailure::Unreachable, $sftpStatus->lastFailure);
        $this->assertNull($sftpStatus->lastSucceededAt);
        $this->assertNull($this->findStatus(self::S3_DESTINATION)->lastFailure);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" failed: unreachable (League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testADestinationThatFailedReceivesTheSnapshotsAtTheNextRun(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->adapterFactory->stopFailing(self::SFTP_DESTINATION);
        $this->clock->sleep(60);
        $outcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(1, $outcomes[0]->sentCount);
        $this->assertSame($this->readLocalSnapshotContentsByFileName([$localSnapshot]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $sftpStatus = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertEquals($this->clock->now(), $sftpStatus->lastSucceededAt);
        $this->assertSame(BackupDestinationFailure::Unreachable, $sftpStatus->lastFailure);
    }

    public function testASnapshotRefusedByTheDestinationStopsNeitherTheOtherSnapshotsNorTheRotationAndIsSentAtTheNextRun(): void
    {
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20200101T000000.000000Z-manual-1maps.json.enc', 'old snapshot');
        $oldestLocalSnapshot = $this->writeLocalSnapshot();
        $refusedLocalSnapshot = $this->writeLocalSnapshot();
        $newestLocalSnapshot = $this->writeLocalSnapshot();
        $refusedFileName = $this->buildFileName($refusedLocalSnapshot);
        $destinationRefusesTheSnapshot = true;
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, static function (string $path) use ($refusedFileName, &$destinationRefusesTheSnapshot): void {
            if ($destinationRefusesTheSnapshot && $path === $refusedFileName) {
                throw new RuntimeException('The server refuses this file');
            }
        });
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3);

        $outcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::failed(self::SFTP_DESTINATION, 2, 1, BackupDestinationFailure::Unexpected)], $outcomes);
        $this->assertSame(
            [$this->buildFileName($oldestLocalSnapshot), $this->buildFileName($newestLocalSnapshot)],
            array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)),
        );
        $statusAfterTheRefusal = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertSame(BackupDestinationFailure::Unexpected, $statusAfterTheRefusal->lastFailure);
        $this->assertNull($statusAfterTheRefusal->lastSucceededAt);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" failed: unexpected (RuntimeException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );

        $destinationRefusesTheSnapshot = false;
        $nextRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunOutcomes);
        $this->assertSame(
            $this->readLocalSnapshotContentsByFileName([$oldestLocalSnapshot, $refusedLocalSnapshot, $newestLocalSnapshot]),
            $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION),
        );
    }

    public function testALocalSnapshotThatCannotBeReadStopsNeitherTheOtherSnapshotsNorTheRotation(): void
    {
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20200101T000000.000000Z-manual-1maps.json.enc', 'old snapshot');
        $oldestLocalSnapshot = $this->writeLocalSnapshot();
        $unreadableLocalSnapshot = $this->writeLocalSnapshot();
        $newestLocalSnapshot = $this->writeLocalSnapshot();
        $this->backupFilesystem->makeUnreadable($this->dataDirectory . '/backups/' . $this->buildFileName($unreadableLocalSnapshot));

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::failed(self::SFTP_DESTINATION, 2, 1, BackupDestinationFailure::Unexpected)], $outcomes);
        $this->assertSame(
            [$this->buildFileName($oldestLocalSnapshot), $this->buildFileName($newestLocalSnapshot)],
            array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)),
        );
        $this->assertSame(BackupDestinationFailure::Unexpected, $this->findStatus(self::SFTP_DESTINATION)->lastFailure);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" failed: unexpected (App\Exception\UnreadableConfigurationBackupException < Symfony\Component\Filesystem\Exception\IOException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAHostThatBecomesUnreachableStopsTheSendAfterASnapshotThatFailedAlone(): void
    {
        $this->writeLocalSnapshot();
        $snapshotTriedOnceTheHostIsUnreachable = $this->writeLocalSnapshot();
        $refusedLocalSnapshot = $this->writeLocalSnapshot();
        $refusedFileName = $this->buildFileName($refusedLocalSnapshot);
        $attemptedFileNames = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, static function (string $path) use ($refusedFileName, &$attemptedFileNames): void {
            $attemptedFileNames[] = $path;
            if ($path === $refusedFileName) {
                throw new RuntimeException('The server refuses this file');
            }

            throw UnableToConnectToSftpHost::atHostname('backup.example.com');
        });

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([$refusedFileName, $this->buildFileName($snapshotTriedOnceTheHostIsUnreachable)], $attemptedFileNames);
        $this->assertEquals([BackupDestinationSynchronizationOutcome::failed(self::SFTP_DESTINATION, 0, 0, BackupDestinationFailure::Unexpected)], $outcomes);
    }

    public function testARemoteSnapshotWithAnotherSizeIsSentAgain(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        $this->writeRemoteFile(self::SFTP_DESTINATION, $this->buildFileName($localSnapshot), 'interrupted upload');

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(1, $outcomes[0]->sentCount);
        $this->assertSame($this->readLocalSnapshotContentsByFileName([$localSnapshot]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
    }

    public function testARemoteSnapshotWithTheSameSizeIsNotSentAgain(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $outcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 0, 0)], $outcomes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function operationHiddenByTheAdapterProvider(): iterable
    {
        yield 'refused delete' => ['refuseDeletes'];
        yield 'truncated write' => ['truncateWrites'];
        yield 'empty listing' => ['listNothing'];
    }

    #[DataProvider('operationHiddenByTheAdapterProvider')]
    public function testAnOperationTheListingDoesNotConfirmIsPermissionDenied(string $misbehaviour): void
    {
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20200101T000000.000000Z-manual-1maps.json.enc', 'old snapshot');
        $this->adapterFactory->{$misbehaviour}(self::SFTP_DESTINATION);

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 2)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(BackupDestinationFailure::PermissionDenied, $outcomes[0]->failure);
        $this->assertSame(BackupDestinationFailure::PermissionDenied, $this->findStatus(self::SFTP_DESTINATION)->lastFailure);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" failed: permission_denied (App\Exception\BackupDestinationCheckFailedException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAMissingSftpDirectoryIsDirectoryNotFoundWhileAnS3PrefixNeedsNoDirectory(): void
    {
        $this->writeLocalSnapshot();
        $this->adapterFactory->removeRootDirectory(self::SFTP_DESTINATION);
        $this->adapterFactory->removeRootDirectory(self::S3_DESTINATION);

        $outcomes = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(BackupDestinationFailure::DirectoryNotFound, $outcomes[0]->failure);
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertNull($outcomes[1]->failure);
        $this->assertSame(1, $outcomes[1]->sentCount);
    }

    public function testSendsGoNewestFirst(): void
    {
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $newestLocalSnapshot = $this->writeLocalSnapshot();
        $this->adapterFactory->advanceClockOnEachWrite(self::SFTP_DESTINATION, $this->clock, 10);

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::stoppedByTimeBudget(self::SFTP_DESTINATION, 1, 0)], $outcomes);
        $this->assertSame([$this->buildFileName($newestLocalSnapshot)], array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
    }

    public function testRotationKeepsTheNewestSnapshotsAndLeavesEveryOtherFileAlone(): void
    {
        $this->writeLocalSnapshot();
        $secondLocalSnapshot = $this->writeLocalSnapshot();
        $newestLocalSnapshot = $this->writeLocalSnapshot();
        $foreignFileNames = ['notes.txt', '20261207-foreign.json.enc', '20261207T090000.000000Z-unknown-reason-1maps.json.enc'];
        foreach ($foreignFileNames as $foreignFileName) {
            $this->writeRemoteFile(self::SFTP_DESTINATION, $foreignFileName, 'not a snapshot of this instance');
        }
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20200101T000000.000000Z-manual-1maps.json.enc', 'old snapshot');

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 2)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 2, 1)], $outcomes);
        $expectedRemoteFileNames = [...$foreignFileNames, $this->buildFileName($secondLocalSnapshot), $this->buildFileName($newestLocalSnapshot)];
        sort($expectedRemoteFileNames);
        $this->assertSame($expectedRemoteFileNames, array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
    }

    public function testARemoteFileNamedWithDigitsOnlyIsLeftAlone(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20261207', 'not a snapshot of this instance');

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 1, 0)], $outcomes);
        $this->assertSame(['20261207', $this->buildFileName($localSnapshot)], $this->adapterFactory->listStoredFileNames(self::SFTP_DESTINATION));
    }

    public function testAfterTheLossOfTheDataVolumeOnlyTheRemoteSnapshotsBeyondTheRetentionAreDeleted(): void
    {
        $oldRemoteFileNames = [];
        for ($day = 1; $day <= 5; ++$day) {
            $oldRemoteFileName = sprintf('202001%02dT030000.000000Z-scheduled-1maps.json.enc', $day);
            $this->writeRemoteFile(self::SFTP_DESTINATION, $oldRemoteFileName, 'snapshot written before the loss');
            $oldRemoteFileNames[] = $oldRemoteFileName;
        }
        $initialLocalSnapshot = $this->writeLocalSnapshot(ConfigurationBackupReason::Initial);

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 1, 3)], $outcomes);
        $this->assertSame(
            [$oldRemoteFileNames[3], $oldRemoteFileNames[4], $this->buildFileName($initialLocalSnapshot)],
            array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)),
        );
    }

    public function testASnapshotDeletedByHandIsNeitherSentAgainNorDeletedAgainAtEachRun(): void
    {
        $this->writeLocalSnapshot();
        $secondLocalSnapshot = $this->writeLocalSnapshot();
        $thirdLocalSnapshot = $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->backupStore->delete($secondLocalSnapshot->id);
        $fourthLocalSnapshot = $this->writeLocalSnapshot();

        $runAfterTheNewSnapshotOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $nextRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 1, 1)], $runAfterTheNewSnapshotOutcomes);
        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 0, 0)], $nextRunOutcomes);
        $this->assertSame(
            [$this->buildFileName($secondLocalSnapshot), $this->buildFileName($thirdLocalSnapshot), $this->buildFileName($fourthLocalSnapshot)],
            array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)),
        );
    }

    public function testTheTimeBudgetStopsTheRunKeepsTheLastResultAndTheNextRunFinishes(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $firstSuccessAt = $this->clock->now();
        for ($snapshotCount = 1; $snapshotCount <= 4; ++$snapshotCount) {
            $this->writeLocalSnapshot();
        }
        $this->adapterFactory->advanceClockOnEachWrite(self::SFTP_DESTINATION, $this->clock, 4);
        $this->logger->cleanLogs();

        $interruptedRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::stoppedByTimeBudget(self::SFTP_DESTINATION, 3, 0)], $interruptedRunOutcomes);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": time budget of 10 s spent, the next run continues'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
        $statusAfterTheInterruptedRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertEquals($firstSuccessAt, $statusAfterTheInterruptedRun->lastSucceededAt);
        $this->assertNull($statusAfterTheInterruptedRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheInterruptedRun->lastAttemptedAt);

        $nextRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunOutcomes);
        $this->assertCount(5, $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertEquals($this->clock->now(), $this->findStatus(self::SFTP_DESTINATION)->lastSucceededAt);
    }

    public function testADestinationThatSpentTheTimeBudgetRunsAfterTheOtherOneNextTime(): void
    {
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $this->adapterFactory->advanceClockOnEachWrite(self::SFTP_DESTINATION, $this->clock, 10);
        $synchronizer = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS);

        $firstRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals(
            [
                BackupDestinationSynchronizationOutcome::stoppedByTimeBudget(self::SFTP_DESTINATION, 1, 0),
                BackupDestinationSynchronizationOutcome::stoppedByTimeBudget(self::S3_DESTINATION, 0, 0),
            ],
            $firstRunOutcomes,
        );
        $this->assertContains(
            'Backup destination "s3://s3.eu-west-3.amazonaws.com/geoloc-backups/production": time budget of 10 s spent, the next run continues',
            $this->cleanLogMessages(LogLevel::WARNING),
        );
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::S3_DESTINATION));

        $secondRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals(BackupDestinationSynchronizationOutcome::succeeded(self::S3_DESTINATION, 2, 0), $secondRunOutcomes[1]);
        $this->assertCount(2, $this->readRemoteFileContentsByPath(self::S3_DESTINATION));

        $this->writeLocalSnapshot();
        $thirdRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals(BackupDestinationSynchronizationOutcome::succeeded(self::S3_DESTINATION, 1, 0), $thirdRunOutcomes[1]);
        $this->assertCount(3, $this->readRemoteFileContentsByPath(self::S3_DESTINATION));
    }

    /**
     * @return iterable<string, array{BackupDestinationSynchronizationTrigger, bool}>
     */
    public static function triggerProvider(): iterable
    {
        yield 'after recording' => [BackupDestinationSynchronizationTrigger::AfterRecording, true];
        yield 'scheduled' => [BackupDestinationSynchronizationTrigger::Scheduled, false];
        yield 'manual' => [BackupDestinationSynchronizationTrigger::Manual, false];
    }

    #[DataProvider('triggerProvider')]
    public function testOnlyARunAfterARecordingRestartsThePhpTimeLimitAndThePreviousLimitIsBackAfterTheRun(BackupDestinationSynchronizationTrigger $trigger, bool $restartsTheTimeLimit): void
    {
        $this->writeLocalSnapshot();
        $maximumExecutionTimesDuringTheRun = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, static function () use (&$maximumExecutionTimesDuringTheRun): void {
            $maximumExecutionTimesDuringTheRun[] = ini_get('max_execution_time');
        });
        $maximumExecutionTimeBeforeTest = (int) ini_get('max_execution_time');
        set_time_limit(300);

        try {
            $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize($trigger);
            $maximumExecutionTimeAfterTheRun = ini_get('max_execution_time');
        } finally {
            set_time_limit($maximumExecutionTimeBeforeTest);
        }

        $this->assertSame([$restartsTheTimeLimit ? '60' : '300'], $maximumExecutionTimesDuringTheRun);
        $this->assertSame('300', $maximumExecutionTimeAfterTheRun);
    }

    public function testARunAfterARecordingIsSkippedWhileAnotherProcessHoldsTheLock(): void
    {
        $this->writeLocalSnapshot();
        $lockHolderProcess = $this->startDestinationSynchronizationLockHolderProcess($this->dataDirectory . '/backups');

        try {
            $startedAt = hrtime(true);
            $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
            $elapsedSeconds = (hrtime(true) - $startedAt) / 1e9;
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertSame([], $outcomes);
        $this->assertLessThan(1, $elapsedSeconds);
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertSame(['Backup destinations: a synchronization is already running'], $this->cleanLogMessages(LogLevel::INFO));
    }

    public function testASnapshotWrittenDuringAPassIsSentByTheNextPass(): void
    {
        $firstLocalSnapshot = $this->writeLocalSnapshot();
        $snapshotsWrittenDuringThePass = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, function () use (&$snapshotsWrittenDuringThePass): void {
            if ([] === $snapshotsWrittenDuringThePass) {
                $snapshotsWrittenDuringThePass[] = $this->writeLocalSnapshot();
            }
        });

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 2, 0)], $outcomes);
        $this->assertSame(
            $this->readLocalSnapshotContentsByFileName([$firstLocalSnapshot, ...$snapshotsWrittenDuringThePass]),
            $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION),
        );
    }

    public function testEachDestinationIsOpenedOncePerRunAFailingOneIncludedWhenTheRunMakesTwoPasses(): void
    {
        $this->writeLocalSnapshot();
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));
        $snapshotsWrittenDuringThePass = [];
        $this->adapterFactory->runBeforeEachWrite(self::S3_DESTINATION, function () use (&$snapshotsWrittenDuringThePass): void {
            if ([] === $snapshotsWrittenDuringThePass) {
                $snapshotsWrittenDuringThePass[] = $this->writeLocalSnapshot();
            }
        });

        $outcomes = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals(
            [
                BackupDestinationSynchronizationOutcome::failed(self::SFTP_DESTINATION, 0, 0, BackupDestinationFailure::Unreachable),
                BackupDestinationSynchronizationOutcome::succeeded(self::S3_DESTINATION, 2, 0),
            ],
            $outcomes,
        );
        $this->assertCount(2, $this->cleanLogMessages(LogLevel::ERROR));
        $this->assertSame(1, $this->adapterFactory->countAdapterCreations(self::SFTP_DESTINATION));
        $this->assertSame(1, $this->adapterFactory->countAdapterCreations(self::S3_DESTINATION));
    }

    public function testASnapshotRecordedDuringTheLastPassIsNotCoveredByTheLastSuccessAndIsSentAtTheNextRun(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $lastCompleteSendAt = $this->clock->now();
        $this->writeLocalSnapshot();
        $snapshotsRecordedDuringTheRun = [];
        $anotherProcessRecordsSnapshots = true;
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, function () use (&$snapshotsRecordedDuringTheRun, &$anotherProcessRecordsSnapshots): void {
            if ($anotherProcessRecordsSnapshots) {
                $this->clock->sleep(1);
                $snapshotsRecordedDuringTheRun[] = $this->writeLocalSnapshot();
            }
        });
        $this->logger->cleanLogs();

        $outcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertCount(3, $snapshotsRecordedDuringTheRun);
        $this->assertEquals(
            [BackupDestinationSynchronizationOutcome::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 3, 0)],
            $outcomes,
        );
        $this->assertArrayNotHasKey($this->buildFileName($snapshotsRecordedDuringTheRun[2]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": a snapshot recorded during this run was not sent, the next run sends it'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
        $statusAfterTheRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertEquals($lastCompleteSendAt, $statusAfterTheRun->lastSucceededAt);
        $this->assertNull($statusAfterTheRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheRun->lastAttemptedAt);

        $anotherProcessRecordsSnapshots = false;
        $nextRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunOutcomes);
        $this->assertCount(5, $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertEquals($this->clock->now(), $this->findStatus(self::SFTP_DESTINATION)->lastSucceededAt);
        $this->assertSame([], $this->cleanLogMessages(LogLevel::WARNING));
    }

    public function testASnapshotRecordedBeforeTheNextDestinationSpendsTheTimeBudgetIsNotCoveredByTheLastSuccess(): void
    {
        $this->writeLocalSnapshot();
        $snapshotsRecordedDuringTheRun = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, function () use (&$snapshotsRecordedDuringTheRun): void {
            $this->clock->sleep(1);
            $snapshotsRecordedDuringTheRun[] = $this->writeLocalSnapshot();
        });
        $this->adapterFactory->advanceClockOnEachWrite(self::S3_DESTINATION, $this->clock, 10);

        $outcomes = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertCount(1, $snapshotsRecordedDuringTheRun);
        $this->assertEquals(
            [
                BackupDestinationSynchronizationOutcome::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 1, 0),
                BackupDestinationSynchronizationOutcome::stoppedByTimeBudget(self::S3_DESTINATION, 1, 0),
            ],
            $outcomes,
        );
        $this->assertArrayNotHasKey($this->buildFileName($snapshotsRecordedDuringTheRun[0]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $sftpStatus = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertNull($sftpStatus->lastSucceededAt);
        $this->assertNull($sftpStatus->lastFailure);
        $this->assertSame(
            [
                'Backup destination "s3://s3.eu-west-3.amazonaws.com/geoloc-backups/production": time budget of 10 s spent, the next run continues',
                'Backup destination "sftp://backup.example.com:22/srv/geoloc": a snapshot recorded during this run was not sent, the next run sends it',
            ],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
    }

    public function testASnapshotRecordedDuringAPassThatEndsAfterTheTimeBudgetIsNotCoveredByTheLastSuccess(): void
    {
        $this->writeLocalSnapshot();
        $snapshotsRecordedDuringTheRun = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, function () use (&$snapshotsRecordedDuringTheRun): void {
            $this->clock->sleep(1);
            $snapshotsRecordedDuringTheRun[] = $this->writeLocalSnapshot();
        });
        $this->adapterFactory->advanceClockOnEachListing(self::SFTP_DESTINATION, $this->clock, 6);

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertCount(1, $snapshotsRecordedDuringTheRun);
        $this->assertEquals(
            [BackupDestinationSynchronizationOutcome::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 1, 0)],
            $outcomes,
        );
        $this->assertArrayNotHasKey($this->buildFileName($snapshotsRecordedDuringTheRun[0]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $statusAfterTheRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertNull($statusAfterTheRun->lastSucceededAt);
        $this->assertNull($statusAfterTheRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheRun->lastAttemptedAt);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": a snapshot recorded during this run was not sent, the next run sends it'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
    }

    public function testALockThatCannotBeTakenIsLoggedWithoutThrowing(): void
    {
        (new Filesystem())->dumpFile($this->dataDirectory . '/backups', 'not a directory');

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([], $outcomes);
        $this->assertSame(
            ['Backup destinations: the synchronization failed (Symfony\Component\Filesystem\Exception\IOException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAStatusThatCannotBeSavedIsLoggedAndTheSnapshotsAreStillSent(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        mkdir($this->dataDirectory . '/backup-destination-status.json');

        $outcomes = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationOutcome::succeeded(self::SFTP_DESTINATION, 1, 0)], $outcomes);
        $this->assertSame([$this->buildFileName($localSnapshot)], array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": the send result could not be saved (Symfony\Component\Filesystem\Exception\IOException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testNoCredentialReachesALogMessageOrItsContext(): void
    {
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, new RuntimeException('Login refused for ' . self::SFTP_DESTINATION_DSN));
        $this->adapterFactory->advanceClockOnEachWrite(self::S3_DESTINATION, $this->clock, 10);

        $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $loggedEntries = $this->logger->cleanLogs();
        $this->assertNotEmpty($loggedEntries);
        foreach ($loggedEntries as [, $loggedMessage, $loggedContext]) {
            $loggedText = $loggedMessage . json_encode($loggedContext, JSON_THROW_ON_ERROR);
            foreach ([self::SFTP_USER_NAME, self::SFTP_PASSWORD, self::S3_ACCESS_KEY_ID, self::S3_SECRET_ACCESS_KEY] as $credential) {
                $this->assertStringNotContainsString($credential, $loggedText);
            }
        }
    }

    private function createSynchronizer(string $configuredDestinations, int $retentionCount = 30): BackupDestinationSynchronizer
    {
        return new BackupDestinationSynchronizer(
            static fn (): ConfiguredBackupDestinations => new ConfiguredBackupDestinations($configuredDestinations, ConfiguredBackupEmailDestinationBuilder::buildInactive()),
            $this->backupStore,
            new ConfigurationBackupRetentionCount((string) $retentionCount),
            $this->adapterFactory,
            new BackupDestinationFailureClassifier(),
            $this->statusStore,
            $this->clock,
            $this->logger,
        );
    }

    private function writeLocalSnapshot(ConfigurationBackupReason $reason = ConfigurationBackupReason::Manual): ConfigurationBackup
    {
        $plainConfigurationJson = json_encode([['mapName' => 'delivery_van_' . bin2hex(random_bytes(4))]], JSON_THROW_ON_ERROR);

        return $this->backupStore->runExclusively(fn (): ConfigurationBackup => $this->backupStore->write($plainConfigurationJson, $reason, 1));
    }

    private function buildFileName(ConfigurationBackup $snapshot): string
    {
        return $this->backupStore->buildBackupFileName($snapshot->id);
    }

    /**
     * @param list<ConfigurationBackup> $snapshots
     *
     * @return array<string, string> sorted by file name
     */
    private function readLocalSnapshotContentsByFileName(array $snapshots): array
    {
        $contentsByFileName = [];
        foreach ($snapshots as $snapshot) {
            $contentsByFileName[$this->buildFileName($snapshot)] = (string) file_get_contents($this->dataDirectory . '/backups/' . $this->buildFileName($snapshot));
        }
        ksort($contentsByFileName);

        return $contentsByFileName;
    }

    /**
     * @return array<string, string> sorted by path
     */
    private function readRemoteFileContentsByPath(string $describedDestination): array
    {
        $remoteFilesystem = new FlysystemFilesystem($this->adapterFactory->getAdapter($describedDestination));

        $contentsByPath = [];
        foreach ($remoteFilesystem->listContents('', false) as $storageAttributes) {
            if ($storageAttributes instanceof FileAttributes) {
                $contentsByPath[$storageAttributes->path()] = $remoteFilesystem->read($storageAttributes->path());
            }
        }
        ksort($contentsByPath);

        return $contentsByPath;
    }

    private function writeRemoteFile(string $describedDestination, string $path, string $contents): void
    {
        (new FlysystemFilesystem($this->adapterFactory->getAdapter($describedDestination)))->write($path, $contents);
    }

    private function findStatus(string $describedDestination): BackupDestinationStatus
    {
        $statuses = $this->statusStore->findAll();
        $this->assertArrayHasKey($describedDestination, $statuses);

        return $statuses[$describedDestination];
    }

    /**
     * @return list<string>
     */
    private function cleanLogMessages(string $logLevel): array
    {
        $logMessages = [];
        foreach ($this->logger->cleanLogs() as [$loggedLevel, $loggedMessage]) {
            if ($loggedLevel === $logLevel) {
                $logMessages[] = $loggedMessage;
            }
        }

        return $logMessages;
    }
}
