<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\BackupDestinationFailure;
use App\Model\BackupDestinationStatus;
use App\Service\BackupDestinationStatusStore;
use App\Service\ConfigurationBackupStore;
use App\Service\DataDirectoryJsonFile;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

class BackupDestinationStatusStoreTest extends KernelTestCase
{
    use TemporarySqliteDatabaseTrait;

    private const string STATUS_FILE_NAME = 'backup-destination-status.json';

    private const string SFTP_DESTINATION = 'sftp://backup.example.com:22/srv/geoloc';

    private const string S3_DESTINATION = 's3://s3.eu-west-3.amazonaws.com/geoloc-backups/production';

    private const string STORED_SFTP_ENTRY = '"sftp://backup.example.com:22/srv/geoloc":{"lastAttemptedAt":"2026-12-07T03:00:00.000000Z","lastSucceededAt":"2026-12-07T02:00:00.000000Z","lastFailedAt":"2026-12-07T03:00:00.000000Z","lastFailure":"unreachable","lastSentBackupId":null}';

    private const string STORED_SFTP_ENTRY_WITHOUT_SENT_BACKUP_ID = '"sftp://backup.example.com:22/srv/geoloc":{"lastAttemptedAt":"2026-12-07T03:00:00.000000Z","lastSucceededAt":"2026-12-07T02:00:00.000000Z","lastFailedAt":"2026-12-07T03:00:00.000000Z","lastFailure":"unreachable"}';

    private const string EMAIL_DESTINATION = 'email://backup@example.org,ops@example.com';

    private const string SENT_BACKUP_ID = '20261207T020000.000000Z-modification-2maps';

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

    public function testSavedStatusIsFoundWithItsThreeDatesInUtcToTheMicrosecondAndItsCause(): void
    {
        $parisTimeZone = new DateTimeZone('Europe/Paris');
        $status = BackupDestinationStatus::neverAttempted()
            ->withSuccess(new DateTimeImmutable('2026-12-07 03:00:00.123456', $parisTimeZone))
            ->withFailure(new DateTimeImmutable('2026-12-07 04:00:00.654321', $parisTimeZone), BackupDestinationFailure::AuthenticationRefused);
        $store = $this->createStore();

        $store->saveAll([self::SFTP_DESTINATION => $status]);

        $foundStatuses = $store->findAll();
        $this->assertSame([self::SFTP_DESTINATION], array_keys($foundStatuses));
        $foundStatus = $foundStatuses[self::SFTP_DESTINATION];
        $this->assertSame('2026-12-07T03:00:00.654321+00:00', $foundStatus->lastAttemptedAt?->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-12-07T02:00:00.123456+00:00', $foundStatus->lastSucceededAt?->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-12-07T03:00:00.654321+00:00', $foundStatus->lastFailedAt?->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame(BackupDestinationFailure::AuthenticationRefused, $foundStatus->lastFailure);
    }

    public function testStatusFileHoldsTheDocumentedJsonInConfigurationOrder(): void
    {
        $statusesOfRun = $this->createStore()->loadForRun([self::SFTP_DESTINATION, self::S3_DESTINATION]);

        $statusesOfRun->saveOne(self::S3_DESTINATION, BackupDestinationStatus::neverAttempted()->withSuccess($this->createUtcDate('2026-12-07 02:00:00')));
        $statusesOfRun->saveOne(self::SFTP_DESTINATION, $this->buildSftpStatus());

        $this->assertSame(
            '{' . self::STORED_SFTP_ENTRY . ',"s3://s3.eu-west-3.amazonaws.com/geoloc-backups/production":{"lastAttemptedAt":"2026-12-07T02:00:00.000000Z","lastSucceededAt":"2026-12-07T02:00:00.000000Z","lastFailedAt":null,"lastFailure":null,"lastSentBackupId":null}}',
            file_get_contents($this->statusFilePath()),
        );
    }

    public function testTheIdOfTheLastSentSnapshotIsSavedAndFoundAgain(): void
    {
        $store = $this->createStore();
        $status = BackupDestinationStatus::neverAttempted()
            ->withSuccess($this->createUtcDate('2026-12-07 02:00:00'))
            ->withSentBackup(self::SENT_BACKUP_ID);

        $store->saveAll([self::EMAIL_DESTINATION => $status]);

        $this->assertSame(self::SENT_BACKUP_ID, $store->findAll()[self::EMAIL_DESTINATION]->lastSentBackupId);
        $this->assertStringContainsString('"lastSentBackupId":"' . self::SENT_BACKUP_ID . '"', (string) file_get_contents($this->statusFilePath()));
    }

    public function testAnEntryWrittenBeforeTheIdOfTheLastSentSnapshotExistedIsFoundWithoutIt(): void
    {
        file_put_contents($this->statusFilePath(), '{' . self::STORED_SFTP_ENTRY_WITHOUT_SENT_BACKUP_ID . '}');

        $foundStatuses = $this->createStore()->findAll();

        $this->assertSame([self::SFTP_DESTINATION], array_keys($foundStatuses));
        $this->assertNull($foundStatuses[self::SFTP_DESTINATION]->lastSentBackupId);
    }

    public function testSavingOneDestinationDuringARunKeepsTheOthers(): void
    {
        $store = $this->createStore();
        $configuredDestinations = [self::SFTP_DESTINATION, self::S3_DESTINATION];
        $store->saveAll([self::SFTP_DESTINATION => $this->buildSftpStatus()]);

        $store->loadForRun($configuredDestinations)->saveOne(self::S3_DESTINATION, BackupDestinationStatus::neverAttempted()->withFailure($this->createUtcDate('2026-12-07 05:00:00'), BackupDestinationFailure::BucketNotFound));

        $foundStatuses = $store->findAll();
        $this->assertSame($configuredDestinations, array_keys($foundStatuses));
        $this->assertSame(BackupDestinationFailure::Unreachable, $foundStatuses[self::SFTP_DESTINATION]->lastFailure);
        $this->assertSame(BackupDestinationFailure::BucketNotFound, $foundStatuses[self::S3_DESTINATION]->lastFailure);
    }

    public function testTheFirstSaveOfARunDropsTheDestinationsNoLongerConfigured(): void
    {
        $store = $this->createStore();
        $store->saveAll([self::SFTP_DESTINATION => $this->buildSftpStatus(), self::S3_DESTINATION => $this->buildSftpStatus()]);
        $statusesOfRun = $store->loadForRun([self::S3_DESTINATION]);
        $this->assertNull($statusesOfRun->find(self::SFTP_DESTINATION));

        $statusesOfRun->saveOne(self::S3_DESTINATION, BackupDestinationStatus::neverAttempted()->withSuccess($this->createUtcDate('2026-12-07 05:00:00')));

        $this->assertSame([self::S3_DESTINATION], array_keys($store->findAll()));
    }

    public function testARunFindsTheStoredStatusThenTheOneItSavedWithoutReadingTheFileAgain(): void
    {
        $store = $this->createStore();
        $store->saveAll([self::SFTP_DESTINATION => $this->buildSftpStatus()]);
        $statusesOfRun = $store->loadForRun([self::SFTP_DESTINATION, self::S3_DESTINATION]);
        $this->assertSame(BackupDestinationFailure::Unreachable, $statusesOfRun->find(self::SFTP_DESTINATION)?->lastFailure);
        $this->assertNull($statusesOfRun->find(self::S3_DESTINATION));
        $savedStatus = BackupDestinationStatus::neverAttempted()->withSuccess($this->createUtcDate('2026-12-07 05:00:00'));

        $statusesOfRun->saveOne(self::S3_DESTINATION, $savedStatus);
        unlink($this->statusFilePath());

        $this->assertSame($savedStatus, $statusesOfRun->find(self::S3_DESTINATION));
    }

    public function testNoStatusFileIsFoundAsNoStatus(): void
    {
        $this->assertSame([], $this->createStore()->findAll());
    }

    public function testStatusFileIsReadableByItsOwnerOnlyAndNoTemporaryFileIsLeft(): void
    {
        $store = $this->createStore();
        $store->saveAll([self::SFTP_DESTINATION => $this->buildSftpStatus()]);
        $store->saveAll([self::SFTP_DESTINATION => $this->buildSftpStatus()]);

        $this->assertSame(0o600, fileperms($this->statusFilePath()) & 0o777);
        $this->assertSame([], glob($this->dataDirectory . '/.backup-destination-status.json.tmp-*'));
    }

    public function testFailedSaveLeavesNoTemporaryFileAndKeepsTheStatusFilePathUntouched(): void
    {
        mkdir($this->statusFilePath());

        try {
            $this->createStore()->saveAll([self::SFTP_DESTINATION => $this->buildSftpStatus()]);
            $this->fail('A status file path that is a directory must refuse the save.');
        } catch (IOException) {
        }

        $this->assertDirectoryExists($this->statusFilePath());
        $this->assertSame([], glob($this->dataDirectory . '/.backup-destination-status.json.tmp-*'));
        $this->assertSame([], $this->createStore()->findAll());
    }

    #[DataProvider('unreadableStatusFileContentsProvider')]
    public function testUnreadableStatusFileIsFoundAsNoStatus(string $statusFileContents): void
    {
        file_put_contents($this->statusFilePath(), $statusFileContents);

        $this->assertSame([], $this->createStore()->findAll());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableStatusFileContentsProvider(): iterable
    {
        yield 'empty file' => [''];
        yield 'not json' => ['not json'];
        yield 'truncated json' => ['{' . substr(self::STORED_SFTP_ENTRY, 0, 60)];
        yield 'json string' => ['"unreachable"'];
        yield 'json null' => ['null'];
    }

    #[DataProvider('unreadableStatusEntryProvider')]
    public function testUnreadableEntryIsLeftOutAndTheOthersAreFound(string $storedS3Values): void
    {
        file_put_contents($this->statusFilePath(), '{' . self::STORED_SFTP_ENTRY . ',"' . self::S3_DESTINATION . '":' . $storedS3Values . '}');

        $foundStatuses = $this->createStore()->findAll();

        $this->assertSame([self::SFTP_DESTINATION], array_keys($foundStatuses));
        $this->assertSame(BackupDestinationFailure::Unreachable, $foundStatuses[self::SFTP_DESTINATION]->lastFailure);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableStatusEntryProvider(): iterable
    {
        $date = '"2026-12-07T02:00:00.000000Z"';

        yield 'entry as a string' => ['"unreachable"'];
        yield 'entry as null' => ['null'];
        yield 'missing last attempt' => ['{"lastSucceededAt":' . $date . ',"lastFailedAt":null,"lastFailure":null}'];
        yield 'missing last success' => ['{"lastAttemptedAt":' . $date . ',"lastFailedAt":null,"lastFailure":null}'];
        yield 'missing last failure date' => ['{"lastAttemptedAt":' . $date . ',"lastSucceededAt":' . $date . ',"lastFailure":null}'];
        yield 'missing cause' => ['{"lastAttemptedAt":' . $date . ',"lastSucceededAt":' . $date . ',"lastFailedAt":null}'];
        yield 'unknown cause' => ['{"lastAttemptedAt":' . $date . ',"lastSucceededAt":null,"lastFailedAt":' . $date . ',"lastFailure":"disk_full"}'];
        yield 'cause as a number' => ['{"lastAttemptedAt":' . $date . ',"lastSucceededAt":null,"lastFailedAt":' . $date . ',"lastFailure":1}'];
        yield 'failure date without cause' => ['{"lastAttemptedAt":' . $date . ',"lastSucceededAt":null,"lastFailedAt":' . $date . ',"lastFailure":null}'];
        yield 'cause without failure date' => ['{"lastAttemptedAt":' . $date . ',"lastSucceededAt":null,"lastFailedAt":null,"lastFailure":"unreachable"}'];
        yield 'success without last attempt' => ['{"lastAttemptedAt":null,"lastSucceededAt":' . $date . ',"lastFailedAt":null,"lastFailure":null}'];
        yield 'date in another format' => ['{"lastAttemptedAt":"2026-12-07 02:00:00","lastSucceededAt":null,"lastFailedAt":null,"lastFailure":null}'];
        yield 'date that does not exist' => ['{"lastAttemptedAt":"2026-13-07T02:00:00.000000Z","lastSucceededAt":null,"lastFailedAt":null,"lastFailure":null}'];
        yield 'sent snapshot id that is no snapshot id' => ['{"lastAttemptedAt":null,"lastSucceededAt":null,"lastFailedAt":null,"lastFailure":null,"lastSentBackupId":"../../etc/passwd"}'];
        yield 'sent snapshot id as a number' => ['{"lastAttemptedAt":null,"lastSucceededAt":null,"lastFailedAt":null,"lastFailure":null,"lastSentBackupId":20261207}'];
        yield 'date as a number' => ['{"lastAttemptedAt":1765072800,"lastSucceededAt":null,"lastFailedAt":null,"lastFailure":null}'];
    }

    public function testEntriesOfAJsonListAreLeftOut(): void
    {
        file_put_contents($this->statusFilePath(), '[{"lastAttemptedAt":null,"lastSucceededAt":null,"lastFailedAt":null,"lastFailure":null}]');

        $this->assertSame([], $this->createStore()->findAll());
    }

    /**
     * The store has no consumer yet, so the container removes it: build it from its dependencies.
     */
    private function createStore(): BackupDestinationStatusStore
    {
        $geolocDataDirectory = static::getContainer()->get(GeolocDataDirectory::class);
        $this->assertInstanceOf(GeolocDataDirectory::class, $geolocDataDirectory);
        $configurationBackupStore = static::getContainer()->get(ConfigurationBackupStore::class);
        $this->assertInstanceOf(ConfigurationBackupStore::class, $configurationBackupStore);

        return new BackupDestinationStatusStore(
            new DataDirectoryJsonFile(new Filesystem(), new OwnerOnlyFileWriter(new Filesystem())),
            static fn (): GeolocDataDirectory => $geolocDataDirectory,
            $configurationBackupStore,
        );
    }

    private function buildSftpStatus(): BackupDestinationStatus
    {
        return BackupDestinationStatus::neverAttempted()
            ->withSuccess($this->createUtcDate('2026-12-07 02:00:00'))
            ->withFailure($this->createUtcDate('2026-12-07 03:00:00'), BackupDestinationFailure::Unreachable);
    }

    private function createUtcDate(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date, new DateTimeZone('UTC'));
    }

    private function statusFilePath(): string
    {
        return $this->dataDirectory . '/' . self::STATUS_FILE_NAME;
    }
}
