<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationSynchronizationRunStatus;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\ConfigurationBackupReason;
use App\Model\BackupDestinationStatus;
use App\Model\BackupDestinationSynchronizationResult;
use App\Model\ConfigurationBackup;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\BackupDestinationStatusStore;
use App\Service\BackupDestinationSynchronizationLock;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfiguredBackupDestinations;
use App\Service\DataDirectoryJsonFile;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupDestinationSynchronizerBuilder;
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
        $this->writeLocalBackup();

        $runResult = $this->createSynchronizer('')->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(BackupDestinationSynchronizationRunStatus::NoDestination, $runResult->status);
        $this->assertSame([], $runResult->destinationResults);
        $this->assertSame([], $this->logger->cleanLogs());
        $this->assertFileDoesNotExist($this->dataDirectory . '/backup-destination-status.json');
        $this->assertSame([], glob($this->dataDirectory . '/backups/*backup-destination-sync*'));
    }

    public function testEachDestinationReceivesEveryBackupWithTheSameBytes(): void
    {
        $localBackups = [$this->writeLocalBackup(), $this->writeLocalBackup(), $this->writeLocalBackup()];

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals(
            [
                BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 3, 0),
                BackupDestinationSynchronizationResult::succeeded(self::S3_DESTINATION, 3, 0),
            ],
            $synchronizationResults,
        );
        foreach ([self::SFTP_DESTINATION, self::S3_DESTINATION] as $describedDestination) {
            $this->assertSame($this->readLocalBackupContentsByFileName($localBackups), $this->readRemoteFileContentsByPath($describedDestination));
            $this->assertEquals($this->clock->now(), $this->findStatus($describedDestination)->lastSucceededAt);
        }
        $this->assertContains(
            'Backup destination "sftp://backup.example.com:22/srv/geoloc": 3 backups sent, 0 deleted by remote rotation',
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testAFailingDestinationDoesNotStopTheNextOne(): void
    {
        $localBackup = $this->writeLocalBackup();
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertSame(BackupDestinationFailure::Unreachable, $synchronizationResults[0]->failure);
        $this->assertNull($synchronizationResults[1]->failure);
        $this->assertSame([$this->buildFileName($localBackup)], array_keys($this->readRemoteFileContentsByPath(self::S3_DESTINATION)));
        $sftpStatus = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertSame(BackupDestinationFailure::Unreachable, $sftpStatus->lastFailure);
        $this->assertNull($sftpStatus->lastSucceededAt);
        $this->assertNull($this->findStatus(self::S3_DESTINATION)->lastFailure);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" failed: unreachable (League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testADestinationThatFailedReceivesTheBackupsAtTheNextRun(): void
    {
        $localBackup = $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->adapterFactory->stopFailing(self::SFTP_DESTINATION);
        $this->clock->sleep(60);
        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertSame(1, $synchronizationResults[0]->sentCount);
        $this->assertSame($this->readLocalBackupContentsByFileName([$localBackup]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $sftpStatus = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertEquals($this->clock->now(), $sftpStatus->lastSucceededAt);
        $this->assertSame(BackupDestinationFailure::Unreachable, $sftpStatus->lastFailure);
    }

    public function testABackupRefusedByTheDestinationStopsNeitherTheOtherBackupsNorTheRotationAndIsSentAtTheNextRun(): void
    {
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20200101T000000.000000Z-manual-1maps.json.enc', 'old backup');
        $oldestLocalBackup = $this->writeLocalBackup();
        $refusedLocalBackup = $this->writeLocalBackup();
        $newestLocalBackup = $this->writeLocalBackup();
        $refusedFileName = $this->buildFileName($refusedLocalBackup);
        $destinationRefusesTheBackup = true;
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, static function (string $path) use ($refusedFileName, &$destinationRefusesTheBackup): void {
            if ($destinationRefusesTheBackup && $path === $refusedFileName) {
                throw new RuntimeException('The server refuses this file');
            }
        });
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3);

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::SFTP_DESTINATION, 2, 1, BackupDestinationFailure::Unexpected)], $synchronizationResults);
        $this->assertSame(
            [$this->buildFileName($oldestLocalBackup), $this->buildFileName($newestLocalBackup)],
            array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)),
        );
        $statusAfterTheRefusal = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertSame(BackupDestinationFailure::Unexpected, $statusAfterTheRefusal->lastFailure);
        $this->assertNull($statusAfterTheRefusal->lastSucceededAt);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" failed: unexpected (RuntimeException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );

        $destinationRefusesTheBackup = false;
        $nextRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunResults);
        $this->assertSame(
            $this->readLocalBackupContentsByFileName([$oldestLocalBackup, $refusedLocalBackup, $newestLocalBackup]),
            $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION),
        );
    }

    public function testALocalBackupThatCannotBeReadStopsNeitherTheOtherBackupsNorTheRotation(): void
    {
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20200101T000000.000000Z-manual-1maps.json.enc', 'old backup');
        $oldestLocalBackup = $this->writeLocalBackup();
        $unreadableLocalBackup = $this->writeLocalBackup();
        $newestLocalBackup = $this->writeLocalBackup();
        $this->backupFilesystem->makeUnreadable($this->dataDirectory . '/backups/' . $this->buildFileName($unreadableLocalBackup));

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::SFTP_DESTINATION, 2, 1, BackupDestinationFailure::Unexpected)], $synchronizationResults);
        $this->assertSame(
            [$this->buildFileName($oldestLocalBackup), $this->buildFileName($newestLocalBackup)],
            array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)),
        );
        $this->assertSame(BackupDestinationFailure::Unexpected, $this->findStatus(self::SFTP_DESTINATION)->lastFailure);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" failed: unexpected (App\Exception\UnreadableConfigurationBackupException < Symfony\Component\Filesystem\Exception\IOException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAHostThatBecomesUnreachableStopsTheSendAfterABackupThatFailedAlone(): void
    {
        $this->writeLocalBackup();
        $backupTriedOnceTheHostIsUnreachable = $this->writeLocalBackup();
        $refusedLocalBackup = $this->writeLocalBackup();
        $refusedFileName = $this->buildFileName($refusedLocalBackup);
        $attemptedFileNames = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, static function (string $path) use ($refusedFileName, &$attemptedFileNames): void {
            $attemptedFileNames[] = $path;
            if ($path === $refusedFileName) {
                throw new RuntimeException('The server refuses this file');
            }

            throw UnableToConnectToSftpHost::atHostname('backup.example.com');
        });

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertSame([$refusedFileName, $this->buildFileName($backupTriedOnceTheHostIsUnreachable)], $attemptedFileNames);
        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::SFTP_DESTINATION, 0, 0, BackupDestinationFailure::Unexpected)], $synchronizationResults);
    }

    public function testARemoteBackupWithAnotherSizeIsSentAgain(): void
    {
        $localBackup = $this->writeLocalBackup();
        $this->writeRemoteFile(self::SFTP_DESTINATION, $this->buildFileName($localBackup), 'interrupted upload');

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertSame(1, $synchronizationResults[0]->sentCount);
        $this->assertSame($this->readLocalBackupContentsByFileName([$localBackup]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
    }

    public function testARemoteBackupWithTheSameSizeIsNotSentAgain(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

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
        $this->writeLocalBackup();
        $this->writeLocalBackup();
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20200101T000000.000000Z-manual-1maps.json.enc', 'old backup');
        $this->adapterFactory->{$misbehaviour}(self::SFTP_DESTINATION);

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 2)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertSame(BackupDestinationFailure::PermissionDenied, $synchronizationResults[0]->failure);
        $this->assertSame(BackupDestinationFailure::PermissionDenied, $this->findStatus(self::SFTP_DESTINATION)->lastFailure);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc" failed: permission_denied (App\Exception\BackupDestinationCheckFailedException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAMissingSftpDirectoryIsDirectoryNotFoundWhileAnS3PrefixNeedsNoDirectory(): void
    {
        $this->writeLocalBackup();
        $this->adapterFactory->removeRootDirectory(self::SFTP_DESTINATION);
        $this->adapterFactory->removeRootDirectory(self::S3_DESTINATION);

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertSame(BackupDestinationFailure::DirectoryNotFound, $synchronizationResults[0]->failure);
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertNull($synchronizationResults[1]->failure);
        $this->assertSame(1, $synchronizationResults[1]->sentCount);
    }

    public function testSendsGoNewestFirst(): void
    {
        $this->writeLocalBackup();
        $this->writeLocalBackup();
        $newestLocalBackup = $this->writeLocalBackup();
        $this->adapterFactory->advanceClockOnEachWrite(self::SFTP_DESTINATION, $this->clock, 10);

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::SFTP_DESTINATION, 1, 0)], $synchronizationResults);
        $this->assertSame([$this->buildFileName($newestLocalBackup)], array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
    }

    public function testRotationKeepsTheNewestBackupsAndLeavesEveryOtherFileAlone(): void
    {
        $this->writeLocalBackup();
        $secondLocalBackup = $this->writeLocalBackup();
        $newestLocalBackup = $this->writeLocalBackup();
        $foreignFileNames = ['notes.txt', '20261207-foreign.json.enc', '20261207T090000.000000Z-unknown-reason-1maps.json.enc'];
        foreach ($foreignFileNames as $foreignFileName) {
            $this->writeRemoteFile(self::SFTP_DESTINATION, $foreignFileName, 'not a backup of this instance');
        }
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20200101T000000.000000Z-manual-1maps.json.enc', 'old backup');

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 2)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 2, 1)], $synchronizationResults);
        $expectedRemoteFileNames = [...$foreignFileNames, $this->buildFileName($secondLocalBackup), $this->buildFileName($newestLocalBackup)];
        sort($expectedRemoteFileNames);
        $this->assertSame($expectedRemoteFileNames, array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
    }

    public function testARemoteFileNamedWithDigitsOnlyIsLeftAlone(): void
    {
        $localBackup = $this->writeLocalBackup();
        $this->writeRemoteFile(self::SFTP_DESTINATION, '20261207', 'not a backup of this instance');

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $synchronizationResults);
        $this->assertSame(['20261207', $this->buildFileName($localBackup)], $this->adapterFactory->listStoredFileNames(self::SFTP_DESTINATION));
    }

    public function testAfterTheLossOfTheDataVolumeOnlyTheRemoteBackupsBeyondTheRetentionAreDeleted(): void
    {
        $oldRemoteFileNames = [];
        for ($day = 1; $day <= 5; ++$day) {
            $oldRemoteFileName = sprintf('202001%02dT030000.000000Z-scheduled-1maps.json.enc', $day);
            $this->writeRemoteFile(self::SFTP_DESTINATION, $oldRemoteFileName, 'backup written before the loss');
            $oldRemoteFileNames[] = $oldRemoteFileName;
        }
        $initialLocalBackup = $this->writeLocalBackup(ConfigurationBackupReason::Initial);

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 3)], $synchronizationResults);
        $this->assertSame(
            [$oldRemoteFileNames[3], $oldRemoteFileNames[4], $this->buildFileName($initialLocalBackup)],
            array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)),
        );
    }

    public function testABackupDeletedByHandIsNeitherSentAgainNorDeletedAgainAtEachRun(): void
    {
        $this->writeLocalBackup();
        $secondLocalBackup = $this->writeLocalBackup();
        $thirdLocalBackup = $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, retentionCount: 3);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->backupStore->delete($secondLocalBackup->id);
        $fourthLocalBackup = $this->writeLocalBackup();

        $runAfterTheNewBackupResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;
        $nextRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 1)], $runAfterTheNewBackupResults);
        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 0, 0)], $nextRunResults);
        $this->assertSame(
            [$this->buildFileName($secondLocalBackup), $this->buildFileName($thirdLocalBackup), $this->buildFileName($fourthLocalBackup)],
            array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)),
        );
    }

    public function testTheTimeBudgetStopsTheRunKeepsTheLastResultAndTheNextRunFinishes(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $firstSuccessAt = $this->clock->now();
        for ($backupCount = 1; $backupCount <= 4; ++$backupCount) {
            $this->writeLocalBackup();
        }
        $this->adapterFactory->advanceClockOnEachWrite(self::SFTP_DESTINATION, $this->clock, 4);
        $this->logger->cleanLogs();

        $interruptedRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::SFTP_DESTINATION, 3, 0)], $interruptedRunResults);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": time budget of 10 s spent, the next run continues'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
        $statusAfterTheInterruptedRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertEquals($firstSuccessAt, $statusAfterTheInterruptedRun->lastSucceededAt);
        $this->assertNull($statusAfterTheInterruptedRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheInterruptedRun->lastAttemptedAt);

        $nextRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunResults);
        $this->assertCount(5, $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertEquals($this->clock->now(), $this->findStatus(self::SFTP_DESTINATION)->lastSucceededAt);
    }

    public function testADestinationThatSpentTheTimeBudgetRunsAfterTheOtherOneNextTime(): void
    {
        $this->writeLocalBackup();
        $this->writeLocalBackup();
        $this->adapterFactory->advanceClockOnEachWrite(self::SFTP_DESTINATION, $this->clock, 10);
        $synchronizer = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS);

        $firstRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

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

        $secondRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals(BackupDestinationSynchronizationResult::succeeded(self::S3_DESTINATION, 2, 0), $secondRunResults[1]);
        $this->assertCount(2, $this->readRemoteFileContentsByPath(self::S3_DESTINATION));

        $this->writeLocalBackup();
        $thirdRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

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
        $this->writeLocalBackup();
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
        $this->writeLocalBackup();
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->dataDirectory . '/backups', BackupDestinationSynchronizationLock::LOCK_NAME);
        $startedAt = $this->clock->now();

        try {
            $runResult = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertSame(BackupDestinationSynchronizationRunStatus::AlreadyRunning, $runResult->status);
        $this->assertSame([], $runResult->destinationResults);
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertSame(['Backup destinations: a synchronization is already running'], $this->cleanLogMessages(LogLevel::INFO));
        $this->assertSame($startedAt->format('U.u'), $this->clock->now()->format('U.u'));
    }

    #[DataProvider('triggersThatWaitProvider')]
    #[Group('slow')]
    public function testARunThatWaitsGivesUpAfterTheMaximumWaitWhileAnotherProcessHoldsTheLock(BackupDestinationSynchronizationTrigger $trigger): void
    {
        $this->writeLocalBackup();
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->dataDirectory . '/backups', BackupDestinationSynchronizationLock::LOCK_NAME);
        $startedAt = $this->clock->now();

        try {
            $runResult = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize($trigger);
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertSame(BackupDestinationSynchronizationRunStatus::AlreadyRunning, $runResult->status);
        $this->assertSame([], $runResult->destinationResults);
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertSame(['Backup destinations: a synchronization is already running'], $this->cleanLogMessages(LogLevel::INFO));
        $this->assertSame(60, $this->clock->now()->getTimestamp() - $startedAt->getTimestamp());
    }

    /**
     * @return iterable<string, array{BackupDestinationSynchronizationTrigger}>
     */
    public static function triggersThatWaitProvider(): iterable
    {
        yield 'scheduled' => [BackupDestinationSynchronizationTrigger::Scheduled];
        yield 'manual' => [BackupDestinationSynchronizationTrigger::Manual];
    }

    public function testABackupWrittenDuringAPassIsSentByTheNextPass(): void
    {
        $firstLocalBackup = $this->writeLocalBackup();
        $backupsWrittenDuringThePass = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, function () use (&$backupsWrittenDuringThePass): void {
            if ([] === $backupsWrittenDuringThePass) {
                $backupsWrittenDuringThePass[] = $this->writeLocalBackup();
            }
        });

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 2, 0)], $synchronizationResults);
        $this->assertSame(
            $this->readLocalBackupContentsByFileName([$firstLocalBackup, ...$backupsWrittenDuringThePass]),
            $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION),
        );
    }

    public function testEachDestinationIsOpenedOncePerRunAFailingOneIncludedWhenTheRunMakesTwoPasses(): void
    {
        $this->writeLocalBackup();
        $this->adapterFactory->failConnectionsTo(self::SFTP_DESTINATION, UnableToConnectToSftpHost::atHostname('backup.example.com'));
        $backupsWrittenDuringThePass = [];
        $this->adapterFactory->runBeforeEachWrite(self::S3_DESTINATION, function () use (&$backupsWrittenDuringThePass): void {
            if ([] === $backupsWrittenDuringThePass) {
                $backupsWrittenDuringThePass[] = $this->writeLocalBackup();
            }
        });

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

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

    public function testABackupRecordedDuringTheLastPassIsNotCoveredByTheLastSuccessAndIsSentAtTheNextRun(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $lastCompleteSendAt = $this->clock->now();
        $this->writeLocalBackup();
        $backupsRecordedDuringTheRun = [];
        $anotherProcessRecordsBackups = true;
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, function () use (&$backupsRecordedDuringTheRun, &$anotherProcessRecordsBackups): void {
            if ($anotherProcessRecordsBackups) {
                $this->clock->sleep(1);
                $backupsRecordedDuringTheRun[] = $this->writeLocalBackup();
            }
        });
        $this->logger->cleanLogs();

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertCount(3, $backupsRecordedDuringTheRun);
        $this->assertEquals(
            [BackupDestinationSynchronizationResult::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 3, 0)],
            $synchronizationResults,
        );
        $this->assertArrayNotHasKey($this->buildFileName($backupsRecordedDuringTheRun[2]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": a backup recorded during this run was not sent, the next run sends it'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
        $statusAfterTheRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertEquals($lastCompleteSendAt, $statusAfterTheRun->lastSucceededAt);
        $this->assertNull($statusAfterTheRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheRun->lastAttemptedAt);

        $anotherProcessRecordsBackups = false;
        $nextRunResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $nextRunResults);
        $this->assertCount(5, $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertEquals($this->clock->now(), $this->findStatus(self::SFTP_DESTINATION)->lastSucceededAt);
        $this->assertSame([], $this->cleanLogMessages(LogLevel::WARNING));
    }

    public function testABackupRecordedBeforeTheNextDestinationSpendsTheTimeBudgetIsNotCoveredByTheLastSuccess(): void
    {
        $this->writeLocalBackup();
        $backupsRecordedDuringTheRun = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, function () use (&$backupsRecordedDuringTheRun): void {
            $this->clock->sleep(1);
            $backupsRecordedDuringTheRun[] = $this->writeLocalBackup();
        });
        $this->adapterFactory->advanceClockOnEachWrite(self::S3_DESTINATION, $this->clock, 10);

        $synchronizationResults = $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertCount(1, $backupsRecordedDuringTheRun);
        $this->assertEquals(
            [
                BackupDestinationSynchronizationResult::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 1, 0),
                BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::S3_DESTINATION, 1, 0),
            ],
            $synchronizationResults,
        );
        $this->assertArrayNotHasKey($this->buildFileName($backupsRecordedDuringTheRun[0]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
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

    public function testABackupRecordedDuringAPassThatEndsAfterTheTimeBudgetIsNotCoveredByTheLastSuccess(): void
    {
        $this->writeLocalBackup();
        $backupsRecordedDuringTheRun = [];
        $this->adapterFactory->runBeforeEachWrite(self::SFTP_DESTINATION, function () use (&$backupsRecordedDuringTheRun): void {
            $this->clock->sleep(1);
            $backupsRecordedDuringTheRun[] = $this->writeLocalBackup();
        });
        $this->adapterFactory->advanceClockOnEachListing(self::SFTP_DESTINATION, $this->clock, 6);

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertCount(1, $backupsRecordedDuringTheRun);
        $this->assertEquals(
            [BackupDestinationSynchronizationResult::missedBackupRecordedDuringRun(self::SFTP_DESTINATION, 1, 0)],
            $synchronizationResults,
        );
        $this->assertArrayNotHasKey($this->buildFileName($backupsRecordedDuringTheRun[0]), $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $statusAfterTheRun = $this->findStatus(self::SFTP_DESTINATION);
        $this->assertNull($statusAfterTheRun->lastSucceededAt);
        $this->assertNull($statusAfterTheRun->lastFailure);
        $this->assertEquals($this->clock->now(), $statusAfterTheRun->lastAttemptedAt);
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": a backup recorded during this run was not sent, the next run sends it'],
            $this->cleanLogMessages(LogLevel::WARNING),
        );
    }

    public function testAnInvalidDestinationConfigurationIsLoggedWithoutThrowingNorSendingAnything(): void
    {
        $this->writeLocalBackup();

        $runResult = $this->createSynchronizer(self::SFTP_DESTINATION_DSN . '?unknown_option=1')->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);

        $this->assertSame(BackupDestinationSynchronizationRunStatus::InvalidConfiguration, $runResult->status);
        $this->assertSame([], $runResult->destinationResults);
        $this->assertStringStartsWith('GEOLOC_BACKUP_DESTINATIONS entry 1:', (string) $runResult->invalidConfigurationMessage);
        $this->assertSame(
            ['Backup destinations: the synchronization failed (App\Exception\InvalidBackupDestinationException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
        $this->assertSame([], $this->readRemoteFileContentsByPath(self::SFTP_DESTINATION));
        $this->assertFileDoesNotExist($this->dataDirectory . '/backup-destination-status.json');
    }

    public function testALockThatCannotBeTakenIsLoggedWithoutThrowing(): void
    {
        (new Filesystem())->dumpFile($this->dataDirectory . '/backups', 'not a directory');

        $runResult = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(BackupDestinationSynchronizationRunStatus::Failed, $runResult->status);
        $this->assertSame([], $runResult->destinationResults);
        $this->assertSame(
            ['Backup destinations: the synchronization failed (Symfony\Component\Filesystem\Exception\IOException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAStatusThatCannotBeSavedIsLoggedAndTheBackupsAreStillSent(): void
    {
        $localBackup = $this->writeLocalBackup();
        mkdir($this->dataDirectory . '/backup-destination-status.json');

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0)], $synchronizationResults);
        $this->assertSame([$this->buildFileName($localBackup)], array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
        $this->assertSame(
            ['Backup destination "sftp://backup.example.com:22/srv/geoloc": the send result could not be saved (Symfony\Component\Filesystem\Exception\IOException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAnEmailDestinationFirstSendsTheNewestBackupOnlyWithItsExactBytesAndKeepsItsId(): void
    {
        $this->writeLocalBackup();
        $this->writeLocalBackup();
        $newestLocalBackup = $this->writeLocalBackup();

        $synchronizationResults = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 1, 0)], $synchronizationResults);
        $sentEmails = $this->mailerTransport->listSentEmails();
        $this->assertCount(1, $sentEmails);
        $attachments = $sentEmails[0]->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertSame($this->buildFileName($newestLocalBackup), $attachments[0]->getFilename());
        $this->assertSame($this->readLocalBackupContentsByFileName([$newestLocalBackup])[$this->buildFileName($newestLocalBackup)], $attachments[0]->getBody());
        $this->assertSame(self::EMAIL_SENDER, $sentEmails[0]->getFrom()[0]->getAddress());
        $this->assertSame(['ops@example.com'], ProgrammableMailerTransport::listRecipientAddresses($sentEmails[0]));
        $emailStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame($newestLocalBackup->id, $emailStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertEquals($this->clock->now(), $emailStatus->lastSucceededAt);
        $this->assertContains(
            'Backup destination "email://ops@example.com": 1 e-mails sent',
            $this->cleanLogMessages(LogLevel::INFO),
        );
    }

    public function testTheEmailHoldsTheInstanceTheDateInTheApplicationZoneTheReasonTheMapCountAndTheEncryptionKeyReminder(): void
    {
        $localBackup = $this->writeLocalBackup(ConfigurationBackupReason::Import);

        $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $sentEmail = $this->mailerTransport->listSentEmails()[0];
        $emailBody = (string) $sentEmail->getTextBody();
        $this->assertSame('Sauvegarde geoloc-map – carte.example.fr – 07/12/2026 10:00:00', $sentEmail->getSubject());
        $this->assertStringContainsString('Instance : carte.example.fr', $emailBody);
        $this->assertStringContainsString('Date : 07/12/2026 10:00:00 (UTC)', $emailBody);
        $this->assertStringContainsString('Motif : Import', $emailBody);
        $this->assertStringContainsString('Cartes : 1', $emailBody);
        $this->assertStringContainsString('GEOLOC_ENCRYPTION_KEY', $emailBody);
        $this->assertStringContainsString($this->buildFileName($localBackup), $emailBody);
        $this->assertStringNotContainsString('delivery_van_', $emailBody . $sentEmail->getAttachments()[0]->getBody());
    }

    public function testAnEmailDestinationSendsOneEmailPerNewBackupAndNothingWhenThereIsNothingNew(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);

        $resultsWithNothingNew = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 0, 0)], $resultsWithNothingNew);
        $this->assertCount(1, $this->mailerTransport->listSentEmails());
        $this->assertEquals($this->clock->now(), $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->lastSucceededAt);

        $newBackup = $this->writeLocalBackup();
        $resultsWithANewBackup = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 1, 0)], $resultsWithANewBackup);
        $this->assertCount(2, $this->mailerTransport->listSentEmails());
        $this->assertSame($newBackup->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'ops@example.com'));
    }

    public function testAnEmailDestinationThatFailedSendsTheMissedBackupsOldestFirstOneEmailEach(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $firstMissedBackup = $this->writeLocalBackup();
        $secondMissedBackup = $this->writeLocalBackup();
        $this->mailerTransport->failSendsWith(new TransportException('Connection could not be established with host "smtp.secret-host.example"'));
        $this->clock->sleep(60);
        $this->logger->cleanLogs();

        $failedResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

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
        $recoveredResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 2, 0)], $recoveredResults);
        $sentAttachmentNames = array_map(static fn (Email $email): string => (string) $email->getAttachments()[0]->getFilename(), $this->mailerTransport->listSentEmails());
        $this->assertSame(
            [
                $this->buildFileName($firstMissedBackup),
                $this->buildFileName($secondMissedBackup),
            ],
            array_slice($sentAttachmentNames, 1),
        );
        $this->assertSame($secondMissedBackup->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'ops@example.com'));
    }

    public function testAnEmailFailureThatConcernsTheWholeDestinationKeepsTheIdOfTheBackupsAlreadySentAndStopsTheDestination(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $firstNewBackup = $this->writeLocalBackup();
        $this->writeLocalBackup();
        $sendCount = 0;
        $this->mailerTransport->runBeforeEachSend(function () use (&$sendCount): void {
            if (2 === ++$sendCount) {
                $this->mailerTransport->failSendsWith(new TransportException('Connection to the mail server lost'));
            }
        });

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::EMAIL_DESTINATION, 1, 0, BackupDestinationFailure::MailServerUnreachable)], $synchronizationResults);
        $this->assertSame($firstNewBackup->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'ops@example.com'));
        $this->assertContains(
            'Backup destination "email://ops@example.com" failed: mail_server_unreachable (Symfony\Component\Mailer\Exception\TransportException)',
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAFailingEmailDestinationDoesNotStopAnSftpDestinationOfTheSameRun(): void
    {
        $localBackup = $this->writeLocalBackup();
        $this->mailerTransport->failSendsWith(new TransportException('Failed to authenticate on SMTP server with username "mail-user"', 535));

        $synchronizationResults = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals(
            [
                BackupDestinationSynchronizationResult::succeeded(self::SFTP_DESTINATION, 1, 0),
                BackupDestinationSynchronizationResult::failed(self::EMAIL_DESTINATION, 0, 0, BackupDestinationFailure::MailAuthenticationRefused),
            ],
            $synchronizationResults,
        );
        $this->assertSame([$this->buildFileName($localBackup)], array_keys($this->readRemoteFileContentsByPath(self::SFTP_DESTINATION)));
        $this->assertSame([], $this->findStatus(self::SFTP_DESTINATION)->emailRecipientStatuses);
    }

    public function testTheTimeBudgetSpentBetweenTwoEmailsKeepsTheIdOfTheFirstOneAndStopsTheDestination(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        $firstNewBackup = $this->writeLocalBackup();
        $this->writeLocalBackup();
        $this->mailerTransport->runBeforeEachSend(fn () => $this->clock->sleep(11));
        $this->logger->cleanLogs();

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::EMAIL_DESTINATION, 1, 0)], $synchronizationResults);
        $stoppedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame($firstNewBackup->id, $stoppedStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertNull($stoppedStatus->lastFailure);
        $this->assertCount(2, $this->mailerTransport->listSentEmails());
    }

    public function testAnEmailStoppedByTheEndOfTheTimeBudgetIsRecordedAsAMailServerFailureAndStaysUnsent(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        $firstNewBackup = $this->writeLocalBackup();
        $this->writeLocalBackup();
        $sendCount = 0;
        $this->mailerTransport->runBeforeEachSend(function () use (&$sendCount): void {
            $this->clock->sleep(7);
            if (2 === ++$sendCount) {
                $this->mailerTransport->failSendsWith(new TransportException('Stopped by the end of the time budget'));
            }
        });

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::EMAIL_DESTINATION, 1, 0, BackupDestinationFailure::MailServerUnreachable)], $synchronizationResults);
        $failedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame($firstNewBackup->id, $failedStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertSame(BackupDestinationFailure::MailServerUnreachable, $failedStatus->lastFailure);
    }

    public function testABackupRecordedWhileTheEmailsAreSentIsSentByTheNextPass(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->writeLocalBackup();
        $backupsRecordedDuringThePass = [];
        $this->mailerTransport->runBeforeEachSend(function () use (&$backupsRecordedDuringThePass): void {
            if ([] === $backupsRecordedDuringThePass) {
                $this->clock->sleep(1);
                $backupsRecordedDuringThePass[] = $this->writeLocalBackup();
            }
        });

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::EMAIL_DESTINATION, 2, 0)], $synchronizationResults);
        $this->assertCount(3, $this->mailerTransport->listSentEmails());
        $this->assertSame($backupsRecordedDuringThePass[0]->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'ops@example.com'));
    }

    public function testARefusedRecipientDoesNotDepriveTheOthersAndACorrectedAddressReceivesTheNewestBackupOnly(): void
    {
        $this->writeLocalBackup();
        $firstBackup = $this->writeLocalBackup();
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));

        $firstResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 1, 0, BackupDestinationFailure::RecipientRejected)], $firstResults);
        $this->assertSame([['ops@example.com', $this->buildFileName($firstBackup)]], $this->listSentEmailsWithRecipientAndAttachment());
        $firstStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame(BackupDestinationFailure::RecipientRejected, $firstStatus->lastFailure);
        $this->assertSame(['zz-typo@example.org'], $firstStatus->listRefusedRecipientAddresses());
        $this->assertSame($firstBackup->id, $firstStatus->findRecipientStatus('zz-typo@example.org')?->firstMissedBackupId);
        $this->assertSame($firstBackup->id, $firstStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertSame(
            ['Backup destination "' . self::TWO_EMAIL_RECIPIENTS_DESTINATION . '": recipient "zz-typo@example.org" refused: recipient_rejected (Symfony\Component\Mailer\Exception\UnexpectedResponseException; smtp code 550)'],
            array_slice($this->cleanLogMessages(LogLevel::ERROR), 0, 1),
        );

        $this->clock->sleep(60);
        $secondBackup = $this->writeLocalBackup();
        $secondResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 1, 0, BackupDestinationFailure::RecipientRejected)], $secondResults);
        $this->assertSame(
            [['ops@example.com', $this->buildFileName($firstBackup)], ['ops@example.com', $this->buildFileName($secondBackup)]],
            $this->listSentEmailsWithRecipientAndAttachment(),
        );

        $this->clock->sleep(60);
        $thirdResults = $this->createSynchronizer('', emailRecipients: self::CORRECTED_TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::CORRECTED_TWO_EMAIL_RECIPIENTS_DESTINATION, 1, 0)], $thirdResults);
        $this->assertSame(
            [
                ['ops@example.com', $this->buildFileName($firstBackup)],
                ['ops@example.com', $this->buildFileName($secondBackup)],
                ['zz@example.org', $this->buildFileName($secondBackup)],
            ],
            $this->listSentEmailsWithRecipientAndAttachment(),
        );
        $correctedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertFalse($correctedStatus->hasFailedSinceLastSuccess());
        $this->assertSame($secondBackup->id, $correctedStatus->findRecipientStatus('zz@example.org')?->lastSentBackupId);
        $this->assertSame($secondBackup->id, $correctedStatus->findRecipientStatus('ops@example.com')?->lastSentBackupId);
        $this->assertTrue($correctedStatus->findRecipientStatus('zz-typo@example.org')?->isRefused());
        $this->assertSame([], $correctedStatus->withOnlyRecipients(['ops@example.com', 'zz@example.org'])->listRefusedRecipientAddresses());
        $this->assertSame([self::EMAIL_STATUS_FILE_KEY], array_keys($this->statusStore->findAll()));
    }

    public function testTwoSynchronizersSharingTheStatusFileWithDifferentRecipientListsSendEachBackupOnceToEachRecipient(): void
    {
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $firstBackup = $this->writeLocalBackup();
        $synchronizerWithTheTypo = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS);
        $synchronizerWithTheCorrection = $this->createSynchronizer('', emailRecipients: self::CORRECTED_TWO_EMAIL_RECIPIENTS);

        $synchronizerWithTheTypo->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $synchronizerWithTheCorrection->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $secondBackup = $this->writeLocalBackup();
        $synchronizerWithTheTypo->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $synchronizerWithTheCorrection->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(
            [
                ['ops@example.com', $this->buildFileName($firstBackup)],
                ['zz@example.org', $this->buildFileName($firstBackup)],
                ['ops@example.com', $this->buildFileName($secondBackup)],
                ['zz@example.org', $this->buildFileName($secondBackup)],
            ],
            $this->listSentEmailsWithRecipientAndAttachment(),
        );
        $statusAfterTheRuns = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertNotNull($statusAfterTheRuns->lastSucceededAt);
        $this->assertSame($secondBackup->id, $statusAfterTheRuns->findRecipientStatus('zz@example.org')?->lastSentBackupId);
        $this->assertSame($secondBackup->id, $statusAfterTheRuns->findRecipientStatus('ops@example.com')?->lastSentBackupId);
    }

    public function testASynchronizerWithoutRecipientsSharingTheStatusFileMakesTheOtherOneSendNoBackupTwiceAndMissNone(): void
    {
        $firstBackup = $this->writeLocalBackup();
        $synchronizerWithRecipients = $this->createSynchronizer(self::SFTP_DESTINATION_DSN, emailRecipients: self::EMAIL_RECIPIENTS);
        $synchronizerWithoutRecipients = $this->createSynchronizer(self::SFTP_DESTINATION_DSN);

        $synchronizerWithRecipients->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $secondBackup = $this->writeLocalBackup();
        $synchronizerWithoutRecipients->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $thirdBackup = $this->writeLocalBackup();
        $synchronizerWithRecipients->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(
            [
                ['ops@example.com', $this->buildFileName($firstBackup)],
                ['ops@example.com', $this->buildFileName($secondBackup)],
                ['ops@example.com', $this->buildFileName($thirdBackup)],
            ],
            $this->listSentEmailsWithRecipientAndAttachment(),
        );
    }

    public function testASynchronizerWithoutTheS3DestinationSharingTheStatusFileKeepsItsStatus(): void
    {
        $this->writeLocalBackup();
        $this->createSynchronizer(self::BOTH_DESTINATION_DSNS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $s3StatusOfTheFirstRun = $this->findStatus(self::S3_DESTINATION);

        $this->clock->sleep(60);
        $this->createSynchronizer(self::SFTP_DESTINATION_DSN)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([self::SFTP_DESTINATION, self::S3_DESTINATION], array_keys($this->statusStore->findAll()));
        $this->assertEquals($s3StatusOfTheFirstRun, $this->findStatus(self::S3_DESTINATION));
    }

    public function testARecipientRefusedAfterADeliveryReceivesTheBackupsAfterItOnceItAcceptsThemAgain(): void
    {
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $missedBackup = $this->writeLocalBackup();
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $refusedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->findRecipientStatus('zz-typo@example.org');
        $this->assertNull($refusedStatus?->firstMissedBackupId);
        $this->assertTrue($refusedStatus?->isRefused());
        $this->mailerTransport->acceptEveryRecipient();
        $this->clock->sleep(60);

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::succeeded(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 1, 0)], $synchronizationResults);
        $this->assertSame(['zz-typo@example.org', $this->buildFileName($missedBackup)], array_slice($this->listSentEmailsWithRecipientAndAttachment()[3], 0, 2));
        $this->assertSame([], $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->listRefusedRecipientAddresses());
    }

    public function testAnAddedRecipientReceivesTheNewestBackupOnly(): void
    {
        $this->writeLocalBackup();
        $this->createSynchronizer('', emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        $this->clock->sleep(60);
        $newestBackup = $this->writeLocalBackup();

        $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(
            [['zz-typo@example.org', $this->buildFileName($newestBackup)], ['ops@example.com', $this->buildFileName($newestBackup)]],
            array_slice($this->listSentEmailsWithRecipientAndAttachment(), 1),
        );
    }

    public function testAMailServerFailureOnTheFirstRecipientStopsTheDestinationAndSavesNothingForTheOthers(): void
    {
        $this->writeLocalBackup();
        $this->mailerTransport->failSendsWith(new TransportException('Connection could not be established with host "smtp.secret-host.example"'));

        $synchronizationResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 0, 0, BackupDestinationFailure::MailServerUnreachable)], $synchronizationResults);
        $failedStatus = $this->findStatus(self::EMAIL_STATUS_FILE_KEY);
        $this->assertSame([], $failedStatus->emailRecipientStatuses);
        $this->assertSame([], $this->mailerTransport->listSentEmails());
    }

    public function testEveryRecipientRefusedFailsTheDestinationWithOneRefusalEach(): void
    {
        $this->writeLocalBackup();
        $refusal = new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550);
        $this->mailerTransport->refuseRecipient('ops@example.com', $refusal);
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', $refusal);

        $synchronizationResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 0, 0, BackupDestinationFailure::RecipientRejected)], $synchronizationResults);
        $this->assertSame(['ops@example.com', 'zz-typo@example.org'], $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->listRefusedRecipientAddresses());
        $this->assertSame([], $this->mailerTransport->listSentEmails());
    }

    public function testARefusalFollowedByTheEndOfTheTimeBudgetStillFailsTheDestination(): void
    {
        $recipientAddresses = 'a-typo@example.org, ops@example.com';
        $describedDestination = 'email://a-typo@example.org,ops@example.com';
        $this->writeLocalBackup();
        $synchronizer = $this->createSynchronizer('', emailRecipients: $recipientAddresses);
        $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        $this->clock->sleep(60);
        $this->writeLocalBackup();
        $this->writeLocalBackup();
        $this->mailerTransport->refuseRecipient('a-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $this->mailerTransport->runBeforeEachSend(fn () => $this->clock->sleep(6));

        $synchronizationResults = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::failed($describedDestination, 1, 0, BackupDestinationFailure::RecipientRejected)], $synchronizationResults);
        $this->assertSame(['a-typo@example.org'], $this->findStatus(self::EMAIL_STATUS_FILE_KEY)->listRefusedRecipientAddresses());
    }

    public function testTheUpToDateRecipientReceivesTheNewestBackupFirstWhileARecipientThatAcceptsAgainCatchesUpUnderTheTimeBudget(): void
    {
        $this->mailerTransport->refuseRecipient('zz-typo@example.org', new UnexpectedResponseException('Expected response code "250/251/252" but got code "550"', 550));
        $missedBackups = [];
        for ($backupIndex = 0; $backupIndex < 5; ++$backupIndex) {
            $this->clock->sleep(60);
            $missedBackups[] = $this->writeLocalBackup();
            $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);
        }
        $this->mailerTransport->acceptEveryRecipient();
        $sentCountBeforeTheServerAcceptsAgain = count($this->mailerTransport->listSentEmails());
        $this->clock->sleep(60);
        $newestBackup = $this->writeLocalBackup();
        $this->mailerTransport->runBeforeEachSend(fn () => $this->clock->sleep(3));

        $synchronizationResults = $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording)->destinationResults;

        $this->assertEquals([BackupDestinationSynchronizationResult::stoppedByTimeBudget(self::TWO_EMAIL_RECIPIENTS_DESTINATION, 4, 0)], $synchronizationResults);
        $this->assertSame(
            [
                ['ops@example.com', $this->buildFileName($newestBackup)],
                ['zz-typo@example.org', $this->buildFileName($missedBackups[0])],
                ['zz-typo@example.org', $this->buildFileName($missedBackups[1])],
                ['zz-typo@example.org', $this->buildFileName($missedBackups[2])],
            ],
            array_slice($this->listSentEmailsWithRecipientAndAttachment(), $sentCountBeforeTheServerAcceptsAgain),
        );
        $this->assertSame($missedBackups[2]->id, $this->findLastSentBackupId(self::EMAIL_STATUS_FILE_KEY, 'zz-typo@example.org'));
    }

    public function testEachBackupIsReadOnceForAllTheRecipients(): void
    {
        $backup = $this->writeLocalBackup();

        $this->createSynchronizer('', emailRecipients: self::TWO_EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertCount(2, $this->mailerTransport->listSentEmails());
        $this->assertSame([$this->dataDirectory . '/backups/' . $this->buildFileName($backup) => 1], $this->backupFilesystem->listReadCountsByFilePath());
    }

    public function testAnEmailDestinationOpensNoRemoteDirectory(): void
    {
        $this->writeLocalBackup();

        $this->createSynchronizer(self::SFTP_DESTINATION_DSN, emailRecipients: self::EMAIL_RECIPIENTS)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame(1, $this->adapterFactory->countAdapterCreations(self::SFTP_DESTINATION));
        $this->assertSame(0, $this->adapterFactory->countAdapterCreations(self::EMAIL_DESTINATION));
    }

    public function testNoCredentialReachesALogMessageOrItsContext(): void
    {
        $this->writeLocalBackup();
        $this->writeLocalBackup();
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

        return BackupDestinationSynchronizerBuilder::build(
            static fn (): ConfiguredBackupDestinations => new ConfiguredBackupDestinations($configuredDestinations, $configuredBackupEmailDestination),
            $this->backupStore,
            $retentionCount,
            $this->adapterFactory,
            $this->statusStore,
            BackupEmailSenderBuilder::build($this->backupStore, $this->clock, $this->mailerTransport),
            $this->clock,
            $this->logger,
        );
    }

    private function writeLocalBackup(ConfigurationBackupReason $reason = ConfigurationBackupReason::Manual): ConfigurationBackup
    {
        $plainConfigurationJson = json_encode([['mapName' => 'delivery_van_' . bin2hex(random_bytes(4))]], JSON_THROW_ON_ERROR);

        return $this->backupStore->runExclusively(fn (): ConfigurationBackup => $this->backupStore->write($plainConfigurationJson, $reason, 1));
    }

    private function buildFileName(ConfigurationBackup $backup): string
    {
        return $this->backupStore->buildBackupFileName($backup->id);
    }

    /**
     * @param list<ConfigurationBackup> $backups
     *
     * @return array<string, string> sorted by file name
     */
    private function readLocalBackupContentsByFileName(array $backups): array
    {
        $contentsByFileName = [];
        foreach ($backups as $backup) {
            $contentsByFileName[$this->buildFileName($backup)] = (string) file_get_contents($this->dataDirectory . '/backups/' . $this->buildFileName($backup));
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
