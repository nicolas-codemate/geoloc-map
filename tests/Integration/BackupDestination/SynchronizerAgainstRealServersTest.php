<?php

declare(strict_types=1);

namespace App\Tests\Integration\BackupDestination;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Enum\ConfigurationBackupReason;
use App\Model\BackupDestinationSynchronizationOutcome;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationFilesystemAdapterFactory;
use App\Service\BackupDestinationStatusStore;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfiguredBackupDestinations;
use App\Service\DataDirectoryJsonFile;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupEmailSenderBuilder;
use App\Tests\Support\ConfiguredBackupEmailDestinationBuilder;
use App\Tests\Support\RealBackupDestinationTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use League\Flysystem\Filesystem as FlysystemFilesystem;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;

#[Group('backup-destinations')]
class SynchronizerAgainstRealServersTest extends KernelTestCase
{
    use RealBackupDestinationTrait;
    use TemporarySqliteDatabaseTrait;

    private const string FOREIGN_FILE_NAME = 'notes.txt';

    // The fixture of the sftp server holds three snapshots of January 2020 there, owned by root.
    private const string OLDEST_UNDELETABLE_SNAPSHOT_FILE_NAME = '20200101T030000.000000Z-scheduled-1maps.json.enc';

    private string $sftpDestinationDsn;

    private string $s3DestinationDsn;

    private string $testDirectoryName;

    private bool $setUpIsComplete = false;

    private BufferingLogger $logger;

    private ConfigurationBackupStore $backupStore;

    private BackupDestinationStatusStore $statusStore;

    protected function setUp(): void
    {
        $this->sftpDestinationDsn = $this->readRealDestinationDsnOrSkip(self::SFTP_PASSWORD_DSN_VARIABLE);
        $this->s3DestinationDsn = $this->readRealDestinationDsnOrSkip(self::S3_DSN_VARIABLE);
        $this->testDirectoryName = 'geoloc-map-sync-test-' . bin2hex(random_bytes(8));

        $this->useTemporarySqliteDatabase('database');
        self::bootKernel();
        $this->logger = new BufferingLogger();

        $container = static::getContainer();
        $fileEncrypter = $container->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);
        $geolocDataDirectory = $container->get(GeolocDataDirectory::class);
        $this->assertInstanceOf(GeolocDataDirectory::class, $geolocDataDirectory);

        $geolocDataDirectoryProvider = static fn (): GeolocDataDirectory => $geolocDataDirectory;
        $this->backupStore = new ConfigurationBackupStore($fileEncrypter, new Filesystem(), new OwnerOnlyFileWriter(new Filesystem()), new NativeClock(), $geolocDataDirectoryProvider);
        $this->statusStore = new BackupDestinationStatusStore(new DataDirectoryJsonFile(new Filesystem(), new OwnerOnlyFileWriter(new Filesystem())), $geolocDataDirectoryProvider, $this->backupStore);
        $this->setUpIsComplete = true;
    }

    protected function tearDown(): void
    {
        if ($this->setUpIsComplete) {
            foreach ([$this->sftpDestinationDsn, $this->s3DestinationDsn] as $destinationDsn) {
                $this->createRealFilesystem($this->resolveRealDestination($destinationDsn))->deleteDirectory($this->testDirectoryName);
            }
            $this->logger->cleanLogs();
        }

        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testSendsTheSnapshotsToEachServerThenRotatesThemThereLeavingAForeignFile(): void
    {
        $sftpTestDirectoryDsn = $this->appendToDsnPath($this->sftpDestinationDsn, $this->testDirectoryName);
        $s3TestPrefixDsn = $this->appendToDsnPath($this->s3DestinationDsn, $this->testDirectoryName);
        $this->createRealFilesystem($this->resolveRealDestination($this->sftpDestinationDsn))->createDirectory($this->testDirectoryName);
        $testDestinationFilesystems = [
            $this->createRealFilesystem($this->resolveRealDestination($sftpTestDirectoryDsn)),
            $this->createRealFilesystem($this->resolveRealDestination($s3TestPrefixDsn)),
        ];
        foreach ($testDestinationFilesystems as $testDestinationFilesystem) {
            $testDestinationFilesystem->write(self::FOREIGN_FILE_NAME, 'written by someone else');
        }
        $this->writeLocalSnapshot();
        $secondLocalSnapshot = $this->writeLocalSnapshot();
        $thirdLocalSnapshot = $this->writeLocalSnapshot();
        $synchronizer = $this->createSynchronizer($sftpTestDirectoryDsn . ' ' . $s3TestPrefixDsn, retentionCount: 2);

        $firstRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([[2, 0, null], [2, 0, null]], $this->summarizeOutcomes($firstRunOutcomes));
        foreach ($testDestinationFilesystems as $testDestinationFilesystem) {
            $this->assertSame(
                $this->readLocalSnapshotContentsByFileName([$secondLocalSnapshot, $thirdLocalSnapshot]),
                $this->readSnapshotContentsByFileName($testDestinationFilesystem),
            );
        }

        $fourthLocalSnapshot = $this->writeLocalSnapshot();
        $secondRunOutcomes = $synchronizer->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([[1, 1, null], [1, 1, null]], $this->summarizeOutcomes($secondRunOutcomes));
        foreach ($testDestinationFilesystems as $testDestinationFilesystem) {
            $this->assertSame(
                $this->readLocalSnapshotContentsByFileName([$thirdLocalSnapshot, $fourthLocalSnapshot]),
                $this->readSnapshotContentsByFileName($testDestinationFilesystem),
            );
            $this->assertArrayHasKey(self::FOREIGN_FILE_NAME, $this->listFileSizesByPath($testDestinationFilesystem));
        }
    }

    public function testADeleteRefusedByTheSftpServerIsPermissionDeniedThroughTheListing(): void
    {
        $readOnlyDirectoryDsn = $this->replaceDsnPath($this->sftpDestinationDsn, self::SFTP_READ_ONLY_DIRECTORY);

        $outcomes = $this->createSynchronizer($readOnlyDirectoryDsn, retentionCount: 2)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([[0, 1, BackupDestinationFailure::PermissionDenied]], $this->summarizeOutcomes($outcomes));
        $readOnlyDirectoryFilesystem = $this->createRealFilesystem($this->resolveRealDestination($readOnlyDirectoryDsn));
        $this->assertArrayHasKey(self::OLDEST_UNDELETABLE_SNAPSHOT_FILE_NAME, $this->listFileSizesByPath($readOnlyDirectoryFilesystem));
        $this->assertSame(
            ['Backup destination "sftp://sftp:22/read-only" failed: permission_denied (App\Exception\BackupDestinationCheckFailedException)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    public function testAWriteRefusedByTheSftpServerIsPermissionDenied(): void
    {
        $this->writeLocalSnapshot();
        $readOnlyDirectoryDsn = $this->replaceDsnPath($this->sftpDestinationDsn, self::SFTP_READ_ONLY_DIRECTORY);

        $outcomes = $this->createSynchronizer($readOnlyDirectoryDsn)->synchronize(BackupDestinationSynchronizationTrigger::Manual);

        $this->assertSame([[0, 0, BackupDestinationFailure::PermissionDenied]], $this->summarizeOutcomes($outcomes));
        $this->assertSame(
            ['Backup destination "sftp://sftp:22/read-only" failed: permission_denied (League\Flysystem\UnableToWriteFile)'],
            $this->cleanLogMessages(LogLevel::ERROR),
        );
    }

    private function createSynchronizer(string $configuredDestinations, int $retentionCount = 30): BackupDestinationSynchronizer
    {
        return new BackupDestinationSynchronizer(
            static fn (): ConfiguredBackupDestinations => new ConfiguredBackupDestinations($configuredDestinations, ConfiguredBackupEmailDestinationBuilder::buildInactive()),
            $this->backupStore,
            new ConfigurationBackupRetentionCount((string) $retentionCount),
            new BackupDestinationFilesystemAdapterFactory(),
            new BackupDestinationFailureClassifier(),
            $this->statusStore,
            BackupEmailSenderBuilder::build($this->backupStore, new NativeClock()),
            new NativeClock(),
            $this->logger,
        );
    }

    private function writeLocalSnapshot(): ConfigurationBackup
    {
        $plainConfigurationJson = json_encode([['mapName' => 'delivery_van_' . bin2hex(random_bytes(4))]], JSON_THROW_ON_ERROR);

        return $this->backupStore->runExclusively(fn (): ConfigurationBackup => $this->backupStore->write($plainConfigurationJson, ConfigurationBackupReason::Manual, 1));
    }

    /**
     * For example sftp://user:password@sftp:22/upload?host_fingerprint=... becomes sftp://user:password@sftp:22/upload/<directory>?host_fingerprint=...
     */
    private function appendToDsnPath(string $destinationDsn, string $directoryName): string
    {
        $dsnParts = explode('?', $destinationDsn, 2);
        $dsnParts[0] = rtrim($dsnParts[0], '/') . '/' . $directoryName;

        return implode('?', $dsnParts);
    }

    private function replaceDsnPath(string $destinationDsn, string $path): string
    {
        $dsnWithReplacedPath = preg_replace('#^([a-z0-9]+://[^/?]+)[^?]*#', '${1}' . $path, $destinationDsn);
        $this->assertIsString($dsnWithReplacedPath);

        return $dsnWithReplacedPath;
    }

    /**
     * @param list<BackupDestinationSynchronizationOutcome> $outcomes
     *
     * @return list<array{int, int, ?BackupDestinationFailure}> sent count, deleted count and failure of each destination
     */
    private function summarizeOutcomes(array $outcomes): array
    {
        return array_map(
            static fn (BackupDestinationSynchronizationOutcome $outcome): array => [$outcome->sentCount, $outcome->deletedCount, $outcome->failure],
            $outcomes,
        );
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
            $fileName = $this->backupStore->buildBackupFileName($snapshot->id);
            $contentsByFileName[$fileName] = $this->backupStore->readEncryptedContents($snapshot->id);
        }
        ksort($contentsByFileName);

        return $contentsByFileName;
    }

    /**
     * @return array<string, string> sorted by file name
     */
    private function readSnapshotContentsByFileName(FlysystemFilesystem $filesystem): array
    {
        $contentsByFileName = [];
        foreach (array_keys($this->listFileSizesByPath($filesystem)) as $path) {
            if (null !== $this->backupStore->parseBackupFileName($path)) {
                $contentsByFileName[$path] = $filesystem->read($path);
            }
        }
        ksort($contentsByFileName);

        return $contentsByFileName;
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
