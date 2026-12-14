<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\ConfigurationBackupReason;
use App\Model\BackupDestinationStatus;
use App\Model\BackupDestinationSynchronizationResult;
use App\Model\ConfigurationBackup;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\BackupDestinationStatusStore;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfiguredBackupDestinations;
use App\Service\DataDirectoryJsonFile;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupEmailSenderBuilder;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\BufferedLogMessagesTrait;
use App\Tests\Support\ConfiguredBackupEmailDestinationBuilder;
use App\Tests\Support\FilesystemWithUnreadableFiles;
use App\Tests\Support\InMemoryBackupDestinationFilesystemAdapterFactory;
use App\Tests\Support\ProgrammableMailerTransport;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem as FlysystemFilesystem;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Email;

class BackupDestinationSynchronizerTest extends KernelTestCase
{
    use BackupsDirectoryLockHolderTrait;
    use BufferedLogMessagesTrait;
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

    private const string EMAIL_RECIPIENTS = 'ops@example.com';
    private const string EMAIL_STATUS_FILE_KEY = 'email://';
    private const string EMAIL_DESTINATION = 'email://ops@example.com';
    private const string TWO_EMAIL_RECIPIENTS = 'ops@example.com, zz-typo@example.org';
    private const string TWO_EMAIL_RECIPIENTS_DESTINATION = 'email://ops@example.com,zz-typo@example.org';
    private const string CORRECTED_TWO_EMAIL_RECIPIENTS = 'ops@example.com, zz@example.org';
    private const string CORRECTED_TWO_EMAIL_RECIPIENTS_DESTINATION = 'email://ops@example.com,zz@example.org';
    private const string EMAIL_SENDER = 'geoloc-map@example.fr';
    private const string MAILER_DSN_SECRET = 'smtp-Secret-Password-7d1e';

    private string $dataDirectory;

    private BufferingLogger $logger;

    private MockClock $clock;

    private ConfigurationBackupStore $backupStore;

    private BackupDestinationStatusStore $statusStore;

    private InMemoryBackupDestinationFilesystemAdapterFactory $adapterFactory;

    private FilesystemWithUnreadableFiles $backupFilesystem;

    private ProgrammableMailerTransport $mailerTransport;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        self::bootKernel();

        $this->logger = new BufferingLogger();
        $this->clock = new MockClock('2026-12-07 10:00:00', 'UTC');
        $this->mailerTransport = new ProgrammableMailerTransport(new NullTransport());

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
        $this->statusStore = new BackupDestinationStatusStore(new DataDirectoryJsonFile(new Filesystem(), new OwnerOnlyFileWriter(new Filesystem())), $geolocDataDirectoryProvider, $this->backupStore);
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

        $synchronizationResults = $this->createSynchronizer('')->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([], $synchronizationResults);
        $this->assertSame([], $this->logger->cleanLogs());
        $this->assertFileDoesNotExist($this->dataDirectory . '/backup-destination-status.json');
        $this->assertSame([], glob($this->dataDirectory . '/backups/*backup-destination-sync*'));
    }

    public function testEachDestinationReceivesEverySnapshotWithTheSameBytes(): void
    {
        $localSnapshots = [$this->writeLocalSnapshot(), $this->writeLocalSnapshot(), $this->writeLocalSnapshot()];

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals(
            [
                BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 3, 0),
                BackupDestinationSynchronizationResult::succeeded(self::S3_DESTINATION, 3, 0),
            ],
            $synchronizationResults,
        );
        foreach ([self::SFTP_DESTINATION, self::S3_DESTINATION] as $describedDestination) {
            $this->assertSame($this->readLocalSnapshotContentsByFileName($localSnapshots), $this->readRemoteFileContentsByPath($describedDestination));
            $this->assertEquals($this->clock->now(), $this->findStatus($describedDestination)->lastSucceededAt);
        }
        $this->assertContains(
            'Backup destination "sftp://backup.example.com:22/srv/geoloc": 3 backups sent, 0 deleted by remote rotation',
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testAFailingDestinationDoesNotStopTheNextOne(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(BackupDestinationFailure::Unreachable, $synchronizationResults[0]->failure);
        $this->assertNull($synchronizationResults[1]->failure);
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
        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(1, $synchronizationResults[0]->sentCount);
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

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::SFTP_DESTINATION, 2, 1, BackupDestinationFailure::Unexpected)], $synchronizationResults);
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
        $nextRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunResults);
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

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::SFTP_DESTINATION, 2, 1, BackupDestinationFailure::Unexpected)], $synchronizationResults);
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

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([$refusedFileName, $this->buildFileName($snapshotTriedOnceTheHostIsUnreachable)], $attemptedFileNames);
        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::SFTP_DESTINATION, 0, 0, BackupDestinationFailure::Unexpected)], $synchronizationResults);
    }

    public function testARemoteSnapshotWithAnotherSizeIsSentAgain(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        $this->writeRemoteFile(self::SFTP_DESTINATION, $this->buildFileName($localSnapshot), 'interrupted upload');

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(1, $synchronizationResults[0]->sentCount);
        $this->assertSame($this->readLocalSnapshotContentsByFileName([$localSnapshot]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
    }

    public function testARemoteSnapshotWithTheSameSizeIsNotSentAgain(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 0, 0)], $synchronizationResults);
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

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 2)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(BackupDestinationFailure::PermissionDenied, $synchronizationResults[0]->failure);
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

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(BackupDestinationFailure::DirectoryNotFound, $synchronizationResults[0]->failure);
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertNull($synchronizationResults[1]->failure);
        $this->assertSame(1, $synchronizationResults[1]->sentCount);
    }

    public function testSendsGoNewestFirst(): void
    {
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $newestLocalSnapshot = $this->writeLocalSnapshot();
        $this->adapterFactory->advanceClockOnEachWrite(self::SFTP_DESTINATION, $this->clock, 10);

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::SFTP_DESTINATION, 1, 0)], $synchronizationResults);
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

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 2)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 2, 1)], $synchronizationResults);
        $expectedRemoteFileNames = [...$foreignFileNames, $this->buildFileName($secondLocalSnapshot), $this->buildFileName($newestLocalSnapshot)];
        sort($expectedRemoteFileNames);
        $this->assertSame($expectedRemoteFileNames, array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
    }

    public function testARemoteFileNamedWithDigitsOnlyIsLeftAlone(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20261207', 'not a snapshot of this instance');

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $synchronizationResults);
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

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 3)], $synchronizationResults);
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

        $runAfterTheNewSnapshotResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $nextRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 1)], $runAfterTheNewSnapshotResults);
        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 0, 0)], $nextRunResults);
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

        $interruptedRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::SFTP_DESTINATION, 3, 0)], $interruptedRunResults);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": time budget of 10 s spent, the next run continues'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
        $statusAfterTheInterruptedRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertEquals($firstSuccessAt, $statusAfterTheInterruptedRun->lastSucceededAt);
        $this->assertNull($statusAfterTheInterruptedRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheInterruptedRun->lastAttemptedAt);

        $nextRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunResults);
        $this->assertCount(5, $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertEquals($this->clock->now(), $this->findStatus(self::SFTP_DESTINATION)->lastSucceededAt);
    }

    public function testADestinationThatSpentTheTimeBudgetRunsAfterTheOtherOneNextTime(): void
    {
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $this->adapterFactory->advanceClockOnEachWrite(self::SFTP_DESTINATION, $this->clock, 10);
        $synchronizer = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS);

        $firstRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals(
            [
                BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::SFTP_DESTINATION, 1, 0),
                BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::S3_DESTINATION, 0, 0),
            ],
            $firstRunResults,
        );
        $this->assertContains(
            'Backup destination "s3://s3.eu-west-3.amazonaws.com/geoloc-backups/production": time budget of 10 s spent, the next run continues',
            $this->cleanLogMessages(LogLevel::WARNING),
        );
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::S3_DESTINATION));

        $secondRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals(BackupDestinationSynchronizationResult::succeeded(self::S3_DESTINATION, 2, 0), $secondRunResults[1]);
        $this->assertCount(2, $this->readRemoteFileContentsByPath(self::S3_DESTINATION));

        $this->writeLocalSnapshot();
        $thirdRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals(BackupDestinationSynchronizationResult::succeeded(self::S3_DESTINATION, 1, 0), $thirdRunResults[1]);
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

    #[Group('slow')]
    public function testARunAfterARecordingIsSkippedWhileAnotherProcessHoldsTheLock(): void
    {
        $this->writeLocalSnapshot();
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->dataDirectory . '/backups', ConfigurationBackupStore::DESTINATION_SYNCHRONIZATION_LOCK_NAME);

        try {
            $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertSame([], $synchronizationResults);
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

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 2, 0)], $synchronizationResults);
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

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals(
            [
                BackupDestinationSynchronizationResult::failed(self::SFTP_DESTINATION, 0, 0, BackupDestinationFailure::Unreachable),
                BackupDestinationSynchronizationResult::succeeded(self::S3_DESTINATION, 2, 0),
            ],
            $synchronizationResults,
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

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertCount(3, $snapshotsRecordedDuringTheRun);
        $this->assertEquals(
            [BackupDestinationSynchronizationResult::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 3, 0)],
            $synchronizationResults,
        );
        $this->assertArrayNotHasKey($this->buildFileName($snapshotsRecordedDuringTheRun[2]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": a backup recorded during this run was not sent, the next run sends it'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
        $statusAfterTheRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertEquals($lastCompleteSendAt, $statusAfterTheRun->lastSucceededAt);
        $this->assertNull($statusAfterTheRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheRun->lastAttemptedAt);

        $anotherProcessRecordsSnapshots = false;
        $nextRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunResults);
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

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertCount(1, $snapshotsRecordedDuringTheRun);
        $this->assertEquals(
            [
                BackupDestinationSynchronizationResult::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 1, 0),
                BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::S3_DESTINATION, 1, 0),
            ],
            $synchronizationResults,
        );
        $this->assertArrayNotHasKey($this->buildFileName($snapshotsRecordedDuringTheRun[0]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $sftpStatus = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertNull($sftpStatus->lastSucceededAt);
        $this->assertNull($sftpStatus->lastFailure);
        $this->assertSame(
            [
                'Backup destination "s3://s3.eu-west-3.amazonaws.com/geoloc-backups/production": time budget of 10 s spent, the next run continues',
                'Backup destination "sftp://backup.example.com:22/srv/geoloc": a backup recorded during this run was not sent, the next run sends it',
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

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertCount(1, $snapshotsRecordedDuringTheRun);
        $this->assertEquals(
            [BackupDestinationSynchronizationResult::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 1, 0)],
            $synchronizationResults,
        );
        $this->assertArrayNotHasKey($this->buildFileName($snapshotsRecordedDuringTheRun[0]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $statusAfterTheRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertNull($statusAfterTheRun->lastSucceededAt);
        $this->assertNull($statusAfterTheRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheRun->lastAttemptedAt);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": a backup recorded during this run was not sent, the next run sends it'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
    }

    public function testALockThatCannotBeTakenIsLoggedWithoutThrowing(): void
    {
        (new Filesystem())->dumpFile($this->dataDirectory . '/backups', 'not a directory');

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([], $synchronizationResults);
        $this->assertSame(
            ['Backup destinations: the synchronization failed (Symfony\Component\Filesystem\Exception\IOException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAStatusThatCannotBeSavedIsLoggedAndTheSnapshotsAreStillSent(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        mkdir($this->dataDirectory . '/backup-destination-status.json');

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $synchronizationResults);
        $this->assertSame([$this->buildFileName($localSnapshot)], array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": the send result could not be saved (Symfony\Component\Filesystem\Exception\IOException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAnEmailDestinationFirstSendsTheNewestSnapshotOnlyWithItsExactBytesAndKeepsItsId(): void
    {
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $newestLocalSnapshot = $this->writeLocalSnapshot();

        $synchronizationResults = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 1, 0)], $synchronizationResults);
        $sentEmails = $this->mailerTransport->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $attachments = $sentEmails[0]->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertSame($this->buildFileName($newestLocalSnapshot), $attachments[0]->getFilename());
        $this->assertSame($this->readLocalSnapshotContentsByFileName([$newestLocalSnapshot])[$this->buildFileName($newestLocalSnapshot)], $attachments[0]->getBody());
        $this->assertSame(self::EMAIL_SENDER, $sentEmails[0]->getFrom()[0]->getAddress());
        $this->assertSame(['ops@example.com'], ProgrammableMailerTransport::listRecipientAddresses($sentEmails[0]));
        $emailStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame($newestLocalSnapshot->id, $emailStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertEquals($this->clock->now(), $emailStatus->lastSucceededAt);
        $this->assertContains(
            'Backup destination "email://ops@example.com": 1 e-mails sent',
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testTheEmailHoldsTheInstanceTheDateInTheApplicationZoneTheReasonTheMapCountAndTheEncryptionKeyReminder(): void
    {
        $localSnapshot = $this->writeLocalSnapshot(ConfigurationBackupReason::Import);

        $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $sentEmail = $this->mailerTransport->listSentEmails()[0];
        $emailBody = (string) $sentEmail->getTextBody();
        $this->assertSame('Sauvegarde geoloc-map – carte.example.fr – 07/12/2026 10:00:00', $sentEmail->getSubject());
        $this->assertStringContainsString('Instance : carte.example.fr', $emailBody);
        $this->assertStringContainsString('Date : 07/12/2026 10:00:00 (UTC)', $emailBody);
        $this->assertStringContainsString('Motif : Import', $emailBody);
        $this->assertStringContainsString('Cartes : 1', $emailBody);
        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY', $emailBody);
        $this->assertStringContainsString($this->buildFileName($localSnapshot), $emailBody);
        $this->assertStringNotContainsString('delivery_van_', $emailBody . $sentEmail->getAttachments()[0]->getBody());
    }

    public function testAnEmailDestinationSendsOneEmailPerNewSnapshotAndNothingWhenThereIsNothingNew(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);

        $resultsWithNothingNew = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 0, 0)], $resultsWithNothingNew);
        $this->assertCount(1, $this->mailerTransport->listSentEmails());
        $this->assertEquals($this->clock->now(), $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->lastSucceededAt);

        $newSnapshot = $this->writeLocalSnapshot();
        $resultsWithANewSnapshot = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 1, 0)], $resultsWithANewSnapshot);
        $this->assertCount(2, $this->mailerTransport->listSentEmails());
        $this->assertSame($newSnapshot->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'ops@example.com'));
    }

    public function testAnEmailDestinationThatFailedSendsTheMissedSnapshotsOldestFirstOneEmailEach(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $firstMissedSnapshot = $this->writeLocalSnapshot();
        $secondMissedSnapshot = $this->writeLocalSnapshot();
        $this->mailerTransport->failSendsWith(new TransportException('Connection could not be established with host "smtp.secret-host.example"'));
        $this->clock->sleep(60);
        $this->logger->cleanLogs();

        $failedResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::EMAIL_DESTINATION, 0, 0, BackupDestinationFailure::MailServerUnreachable)], $failedResults);
        $failedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame(BackupDestinationFailure::MailServerUnreachable, $failedStatus->lastFailure);
        $this->assertNotNull($failedStatus->lastSucceededAt);
        $this->assertSame(
            ['Backup destination "email://ops@example.com" failed: mail_server_unreachable (Symfony\Component\Mailer\Exception\TransportException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );

        $this->mailerTransport->failSendsWith(null);
        $this->clock->sleep(60);
        $recoveredResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 2, 0)], $recoveredResults);
        $sentAttachmentNames = array_map(static fn (Email $email): string => (string) $email->getAttachments()[0]->getFilename(), $this->mailerTransport->listSentEmails());
        $this->assertSame(
            [
                $this->buildFileName($firstMissedSnapshot),
                $this->buildFileName($secondMissedSnapshot),
            ],
            array_slice($sentAttachmentNames, 1),
        );
        $this->assertSame($secondMissedSnapshot->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'ops@example.com'));
    }

    public function testAnEmailFailureThatConcernsTheWholeDestinationKeepsTheIdOfTheSnapshotsAlreadySentAndStopsTheDestination(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $firstNewSnapshot = $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $sendCount = 0;
        $this->mailerTransport->runBeforeEachSend(function () use (&$sendCount): void {
            if (2 === ++$sendCount) {
                $this->mailerTransport->failSendsWith(new TransportException('Connection to the mail server lost'));
            }
        });

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::EMAIL_DESTINATION, 1, 0, BackupDestinationFailure::MailServerUnreachable)], $synchronizationResults);
        $this->assertSame($firstNewSnapshot->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'ops@example.com'));
        $this->assertContains(
            'Backup destination "email://ops@example.com" failed: mail_server_unreachable (Symfony\Component\Mailer\Exception\TransportException)',
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAFailingEmailDestinationDoesNotStopAnSftpDestinationOfTheSameRun(): void
    {
        $localSnapshot = $this->writeLocalSnapshot();
        $this->mailerTransport->failSendsWith(new TransportException('Failed to authenticate on SMTP server with username "mail-user"', 535));

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals(
            [
                BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0),
                BackupDestinationSynchronizationResult::failed(self::EMAIL_DESTINATION, 0, 0, BackupDestinationFailure::MailAuthenticationRefused),
            ],
            $synchronizationResults,
        );
        $this->assertSame([$this->buildFileName($localSnapshot)], array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
        $this->assertSame([], $this->findStatus(self::SFTP_DESTINATION)->emailRecipientStatuses);
    }

    public function testTheTimeBudgetSpentBetweenTwoEmailsKeepsTheIdOfTheFirstOneAndStopsTheDestination(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        $firstNewSnapshot = $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $this->mailerTransport->runBeforeEachSend(fn () => $this->clock->sleep(11));
        $this->logger->cleanLogs();

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::EMAIL_DESTINATION, 1, 0)], $synchronizationResults);
        $stoppedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame($firstNewSnapshot->id, $stoppedStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertNull($stoppedStatus->lastFailure);
        $this->assertCount(2, $this->mailerTransport->listSentEmails());
    }

    public function testAnEmailStoppedByTheEndOfTheTimeBudgetIsRecordedAsAMailServerFailureAndStaysUnsent(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        $firstNewSnapshot = $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $sendCount = 0;
        $this->mailerTransport->runBeforeEachSend(function () use (&$sendCount): void {
            $this->clock->sleep(7);
            if (2 === ++$sendCount) {
                $this->mailerTransport->failSendsWith(new TransportException('Stopped by the end of the time budget'));
            }
        });

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::EMAIL_DESTINATION, 1, 0, BackupDestinationFailure::MailServerUnreachable)], $synchronizationResults);
        $failedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame($firstNewSnapshot->id, $failedStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertSame(BackupDestinationFailure::MailServerUnreachable, $failedStatus->lastFailure);
    }

    public function testASnapshotRecordedWhileTheEmailsAreSentIsSentByTheNextPass(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->writeLocalSnapshot();
        $snapshotsRecordedDuringThePass = [];
        $this->mailerTransport->runBeforeEachSend(function () use (&$snapshotsRecordedDuringThePass): void {
            if ([] === $snapshotsRecordedDuringThePass) {
                $this->clock->sleep(1);
                $snapshotsRecordedDuringThePass[] = $this->writeLocalSnapshot();
            }
        });

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 2, 0)], $synchronizationResults);
        $this->assertCount(3, $this->mailerTransport->listSentEmails());
        $this->assertSame($snapshotsRecordedDuringThePass[0]->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'ops@example.com'));
    }

    public function testARefusedRecipientDoesNotDepriveTheOthersAndACorrectedAddressReceivesTheNewestSnapshotOnly(): void
    {
        $this->writeLocalSnapshot();
        $firstSnapshot = $this->writeLocalSnapshot();
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));

        $firstResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 1, 0, BackupDestinationFailure::RecipientRejected)], $firstResults);
        $this->assertSame([['ops@example.com', $this->buildFileName($firstSnapshot)]], $this->listSentEmailsWithRecipientAndAttachment());
        $firstStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame(BackupDestinationFailure::RecipientRejected, $firstStatus->lastFailure);
        $this->assertSame(['zz-typo@example.org'], $firstStatus->listRefusedRecipientAddresses());
        $this->assertSame($firstSnapshot->id, $firstStatus->findRecipientStatus('zz-typo@example.org')?->firstMissedBackupId);
        $this->assertSame($firstSnapshot->id, $firstStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertSame(
            ['Backup destination "' . self::TWO_EMAIL_RECIPIENTS_DESTINATION . '": recipient "zz-typo@example.org" refused: recipient_rejected (Symfony\Component\Mailer\Exception\UnexpectedResponseException; smtp code 550)'],
            array_slice($this->cleanLogMessages(LogLevel::ERROR), 0, 1),
        );

        $this->clock->sleep(60);
        $secondSnapshot = $this->writeLocalSnapshot();
        $secondResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 1, 0, BackupDestinationFailure::RecipientRejected)], $secondResults);
        $this->assertSame(
            [['ops@example.com', $this->buildFileName($firstSnapshot)], ['ops@example.com', $this->buildFileName($secondSnapshot)]],
            $this->listSentEmailsWithRecipientAndAttachment(),
        );

        $this->clock->sleep(60);
        $thirdResults = $this->createSynchronizer('', emailRecipients: self::CORRECTED_TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::CORRECTED_TWO_EMAIL_RECIPIENTS_DESTINATION, 1, 0)], $thirdResults);
        $this->assertSame(
            [
                ['ops@example.com', $this->buildFileName($firstSnapshot)],
                ['ops@example.com', $this->buildFileName($secondSnapshot)],
                ['zz@example.org', $this->buildFileName($secondSnapshot)],
            ],
            $this->listSentEmailsWithRecipientAndAttachment(),
        );
        $correctedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertFalse($correctedStatus->hasFailedSinceLastSuccess());
        $this->assertSame($secondSnapshot->id, $correctedStatus->findRecipientStatus('zz@example.org')?->lastSentBackupId);
        $this->assertSame($secondSnapshot->id, $correctedStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertTrue($correctedStatus->findRecipientStatus('zz-typo@example.org')?->isRefused());
        $this->assertSame([], $correctedStatus->withOnlyRecipients(['ops@example.com', 'zz@example.org'])->listRefusedRecipientAddresses());
        $this->assertSame([self::EMAIL_STATUS_FILE_KEY], array_keys($this->statusStore->findAll()));
    }

    public function testTwoSynchronizersSharingTheStatusFileWithDifferentRecipientListsSendEachBackupOnceToEachRecipient(): void
    {
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $firstSnapshot = $this->writeLocalSnapshot();
        $synchronizerWithTheTypo = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS);
        $synchronizerWithTheCorrection = $this->createSynchronizer('', emailRecipients: self::CORRECTED_TWO_EMAIL_RECIPIENTS);

        $synchronizerWithTheTypo->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $synchronizerWithTheCorrection->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $secondSnapshot = $this->writeLocalSnapshot();
        $synchronizerWithTheTypo->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $synchronizerWithTheCorrection->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(
            [
                ['ops@example.com', $this->buildFileName($firstSnapshot)],
                ['zz@example.org', $this->buildFileName($firstSnapshot)],
                ['ops@example.com', $this->buildFileName($secondSnapshot)],
                ['zz@example.org', $this->buildFileName($secondSnapshot)],
            ],
            $this->listSentEmailsWithRecipientAndAttachment(),
        );
        $statusAfterTheRuns = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertNotNull($statusAfterTheRuns->lastSucceededAt);
        $this->assertSame($secondSnapshot->id, $statusAfterTheRuns->findRecipientStatus('zz@example.org')?->lastSentBackupId);
        $this->assertSame($secondSnapshot->id, $statusAfterTheRuns->findRecipientStatus('ops@example.com')?->lastSentBackupId);
    }

    public function testASynchronizerWithoutRecipientsSharingTheStatusFileMakesTheOtherOneSendNoBackupTwiceAndMissNone(): void
    {
        $firstSnapshot = $this->writeLocalSnapshot();
        $synchronizerWithRecipients = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizerWithoutRecipients = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);

        $synchronizerWithRecipients->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $secondSnapshot = $this->writeLocalSnapshot();
        $synchronizerWithoutRecipients->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $thirdSnapshot = $this->writeLocalSnapshot();
        $synchronizerWithRecipients->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(
            [
                ['ops@example.com', $this->buildFileName($firstSnapshot)],
                ['ops@example.com', $this->buildFileName($secondSnapshot)],
                ['ops@example.com', $this->buildFileName($thirdSnapshot)],
            ],
            $this->listSentEmailsWithRecipientAndAttachment(),
        );
    }

    public function testASynchronizerWithoutTheS3DestinationSharingTheStatusFileKeepsItsStatus(): void
    {
        $this->writeLocalSnapshot();
        $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $s3StatusOfTheFirstRun = $this->findStatus(self::S3_DESTINATION);

        $this->clock->sleep(60);
        $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([self::SFTP_DESTINATION, self::S3_DESTINATION], array_keys($this->statusStore->findAll()));
        $this->assertEquals($s3StatusOfTheFirstRun, $this->findStatus(self::S3_DESTINATION));
    }

    public function testARecipientRefusedAfterADeliveryReceivesTheSnapshotsAfterItOnceItAcceptsThemAgain(): void
    {
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $missedSnapshot = $this->writeLocalSnapshot();
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $refusedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->findRecipientStatus('zz-typo@example.org');
        $this->assertNull($refusedStatus?->firstMissedBackupId);
        $this->assertTrue($refusedStatus?->isRefused());
        $this->mailerTransport->acceptEveryRecipient();
        $this->clock->sleep(60);

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 1, 0)], $synchronizationResults);
        $this->assertSame(['zz-typo@example.org', $this->buildFileName($missedSnapshot)], array_slice($this->listSentEmailsWithRecipientAndAttachment()[3], 0, 2));
        $this->assertSame([], $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->listRefusedRecipientAddresses());
    }

    public function testAnAddedRecipientReceivesTheNewestSnapshotOnly(): void
    {
        $this->writeLocalSnapshot();
        $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $newestSnapshot = $this->writeLocalSnapshot();

        $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(
            [['zz-typo@example.org', $this->buildFileName($newestSnapshot)], ['ops@example.com', $this->buildFileName($newestSnapshot)]],
            array_slice($this->listSentEmailsWithRecipientAndAttachment(), 1),
        );
    }

    public function testAMailServerFailureOnTheFirstRecipientStopsTheDestinationAndSavesNothingForTheOthers(): void
    {
        $this->writeLocalSnapshot();
        $this->mailerTransport->failSendsWith(new TransportException('Connection could not be established with host "smtp.secret-host.example"'));

        $synchronizationResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 0, 0, BackupDestinationFailure::MailServerUnreachable)], $synchronizationResults);
        $failedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame([], $failedStatus->emailRecipientStatuses);
        $this->assertSame([], $this->mailerTransport->listSentEmails());
    }

    public function testEveryRecipientRefusedFailsTheDestinationWithOneRefusalEach(): void
    {
        $this->writeLocalSnapshot();
        $refusal = new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550);
        $this->mailerTransport->refuseRecipient('ops@example.com', $refusal);
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', $refusal);

        $synchronizationResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 0, 0, BackupDestinationFailure::RecipientRejected)], $synchronizationResults);
        $this->assertSame(['ops@example.com', 'zz-typo@example.org'], $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->listRefusedRecipientAddresses());
        $this->assertSame([], $this->mailerTransport->listSentEmails());
    }

    public function testARefusalFollowedByTheEndOfTheTimeBudgetStillFailsTheDestination(): void
    {
        $recipientAddresses = 'a-typo@example.org, ops@example.com';
        $describedDestination = 'email://a-typo@example.org,ops@example.com';
        $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer('', emailRecipients: $recipientAddresses);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        $this->clock->sleep(60);
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $this->mailerTransport->refuseRecipient('a-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $this->mailerTransport->runBeforeEachSend(fn () => $this->clock->sleep(6));

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationResult::failed($describedDestination, 1, 0, BackupDestinationFailure::RecipientRejected)], $synchronizationResults);
        $this->assertSame(['a-typo@example.org'], $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->listRefusedRecipientAddresses());
    }

    public function testTheUpToDateRecipientReceivesTheNewestSnapshotFirstWhileARecipientThatAcceptsAgainCatchesUpUnderTheTimeBudget(): void
    {
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $missedSnapshots = [];
        for ($snapshotIndex = 0; $snapshotIndex < 5; ++$snapshotIndex) {
            $this->clock->sleep(60);
            $missedSnapshots[] = $this->writeLocalSnapshot();
            $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        }
        $this->mailerTransport->acceptEveryRecipient();
        $sentCountBeforeTheServerAcceptsAgain = count($this->mailerTransport->listSentEmails());
        $this->clock->sleep(60);
        $newestSnapshot = $this->writeLocalSnapshot();
        $this->mailerTransport->runBeforeEachSend(fn () => $this->clock->sleep(3));

        $synchronizationResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertEquals([BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 4, 0)], $synchronizationResults);
        $this->assertSame(
            [
                ['ops@example.com', $this->buildFileName($newestSnapshot)],
                ['zz-typo@example.org', $this->buildFileName($missedSnapshots[0])],
                ['zz-typo@example.org', $this->buildFileName($missedSnapshots[1])],
                ['zz-typo@example.org', $this->buildFileName($missedSnapshots[2])],
            ],
            array_slice($this->listSentEmailsWithRecipientAndAttachment(), $sentCountBeforeTheServerAcceptsAgain),
        );
        $this->assertSame($missedSnapshots[2]->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'zz-typo@example.org'));
    }

    public function testEachSnapshotIsReadOnceForAllTheRecipients(): void
    {
        $snapshot = $this->writeLocalSnapshot();

        $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertCount(2, $this->mailerTransport->listSentEmails());
        $this->assertSame([$this->dataDirectory . '/backups/' . $this->buildFileName($snapshot) => 1], $this->backupFilesystem->listReadCountsByFilePath());
    }

    public function testAnEmailDestinationOpensNoRemoteDirectory(): void
    {
        $this->writeLocalSnapshot();

        $this->createSynchronizer(self::SFTP_DESTINATION_DSN, emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(1, $this->adapterFactory->countAdapterCreations(self::SFTP_DESTINATION));
        $this->assertSame(0, $this->adapterFactory->countAdapterCreations(self::EMAIL_DESTINATION));
    }

    public function testNoCredentialReachesALogMessageOrItsContext(): void
    {
        $this->writeLocalSnapshot();
        $this->writeLocalSnapshot();
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, new RuntimeException('Login refused for ' . self::SFTP_DESTINATION_DSN));
        $this->adapterFactory->advanceClockOnEachWrite(self::S3_DESTINATION, $this->clock, 10);
        $this->mailerTransport->failSendsWith(new TransportException('Could not send through smtp://mail-user:' . self::MAILER_DSN_SECRET . '@smtp.example.com:587'));

        $this->createSynchronizer(self::BOTH_DESTINATION_DSNS, emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $loggedEntries = $this->logger->cleanLogs();
        $this->assertNotEmpty($loggedEntries);
        foreach ($loggedEntries as [, $loggedMessage, $loggedContext]) {
            $loggedText = $loggedMessage . json_encode($loggedContext, JSON_THROW_ON_ERROR);
            foreach ([self::SFTP_USER_NAME, self::SFTP_PASSWORD, self::S3_ACCESS_KEY_ID, self::S3_SECRET_ACCESS_KEY, self::MAILER_DSN_SECRET, 'mail-user'] as $credential) {
                $this->assertStringNotContainsString($credential, $loggedText);
            }
        }
    }

    private function createSynchronizer(string $configuredDestinations, int $retentionCount = 30, string $emailRecipients = ''): BackupDestinationSynchronizer
    {
        $configuredBackupEmailDestination = ConfiguredBackupEmailDestinationBuilder::build($emailRecipients, '' === $emailRecipients ? '' : self::EMAIL_SENDER);

        return new BackupDestinationSynchronizer(
            static fn (): ConfiguredBackupDestinations => new ConfiguredBackupDestinations($configuredDestinations, $configuredBackupEmailDestination),
            $this->backupStore,
            new ConfigurationBackupRetentionCount((string) $retentionCount),
            $this->adapterFactory,
            new BackupDestinationFailureClassifier(),
            $this->statusStore,
            BackupEmailSenderBuilder::build($this->backupStore, $this->clock, $this->mailerTransport),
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

    private function findLastSentBackupId(string $statusFileKey, string $recipientAddress): ?string
    {
        return $this->findStatus($statusFileKey)->findRecipientStatus($recipientAddress)?->lastSentBackupId;
    }

    /**
     * @return list<list<string>> the recipients of each e-mail the transport accepted, in sending order, each with the name of its attachment
     */
    private function listSentEmailsWithRecipientAndAttachment(): array
    {
        return array_map(
            fn (Email $email): array => [...ProgrammableMailerTransport::listRecipientAddresses($email), (string) $email->getAttachments()[0]->getFilename()],
            $this->mailerTransport->listSentEmails(),
        );
    }

    private function findStatus(string $statusFileKey): BackupDestinationStatus
    {
        $statuses = $this->statusStore->findAll();
        $this->assertArrayHasKey($statusFileKey, $statuses);

        return $statuses[$statusFileKey];
    }
}
