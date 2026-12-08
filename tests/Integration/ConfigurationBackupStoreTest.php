<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Exception\UnreadableConfigurationBackupException;
use App\Service\ConfigurationBackup;
use App\Service\ConfigurationBackupStore;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

class ConfigurationBackupStoreTest extends KernelTestCase
{
    use BackupsDirectoryLockHolderTrait;
    use TemporarySqliteDatabaseTrait;

    private const string SECRET_MARKER = 'secret-configuration-backup-marker-8e1f5a';

    private const string ANOTHER_VALID_ENCRYPTION_KEY = 'dTgcnM0BFjqNDkk24tOKjVdqGC3b7PHXqxdsakH_Vbs';

    private const string MOCKED_NOW_IN_UTC = '2026-12-07 09:00:00';

    private const string BACKUP_ID_AT_MOCKED_NOW = '20261207T090000.000000Z-manual-1maps';

    private string $dataDirectory;

    private string $backupsDirectory;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->backupsDirectory = $this->dataDirectory . '/backups';
        $this->clock = new MockClock(self::MOCKED_NOW_IN_UTC, 'UTC');
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testWrittenBackupIsListedFoundAndReadBack(): void
    {
        $plainConfigurationJson = $this->buildConfigurationJsonWithSecret();
        $store = $this->createStore();

        $writtenBackup = $this->writeBackup($store, $plainConfigurationJson, ConfigurationBackupReason::Manual, 1);

        $this->assertSame(self::BACKUP_ID_AT_MOCKED_NOW, $writtenBackup->id);
        $this->assertSame('2026-12-07T09:00:00.000000+00:00', $writtenBackup->createdAt->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame(ConfigurationBackupReason::Manual, $writtenBackup->reason);
        $this->assertSame(1, $writtenBackup->mapCount);
        $this->assertSame(filesize($this->backupFilePath($writtenBackup->id)), $writtenBackup->sizeInBytes);
        $this->assertEquals([$writtenBackup], $store->list());
        $this->assertEquals($writtenBackup, $store->find($writtenBackup->id));
        $this->assertSame($plainConfigurationJson, $store->readDecryptedContents($writtenBackup->id));
    }

    public function testBackupIdMatchesTheRouteRequirement(): void
    {
        $writtenBackup = $this->writeBackup($this->createStore(), '[]', ConfigurationBackupReason::BeforeRestore, 12);

        $this->assertSame('20261207T090000.000000Z-before-restore-12maps', $writtenBackup->id);
        $this->assertMatchesRegularExpression('/^' . ConfigurationBackupStore::BACKUP_ID_REQUIREMENT . '$/', $writtenBackup->id);
    }

    public function testBackupIsEncryptedAndReadableByItsOwnerOnly(): void
    {
        $writtenBackup = $this->writeBackup($this->createStore(), $this->buildConfigurationJsonWithSecret(), ConfigurationBackupReason::Manual, 1);

        $backupFilePath = $this->backupFilePath($writtenBackup->id);
        $encryptedContents = file_get_contents($backupFilePath);
        $this->assertIsString($encryptedContents);
        // assertStringNotContainsString() would print the whole binary file on failure.
        $this->assertSame(0, substr_count($encryptedContents, self::SECRET_MARKER), 'The secret is readable in the backup file.');
        $this->assertSame(0o600, fileperms($backupFilePath) & 0o777);
        $this->assertSame(0o700, fileperms($this->backupsDirectory) & 0o777);
    }

    public function testRotationKeepsTheNewestBackupsAndNeverTouchesForeignFiles(): void
    {
        $store = $this->createStore();
        $firstBackup = $this->writeBackup($store, '[1]', ConfigurationBackupReason::Modification, 1);
        $foreignFilePaths = [
            $this->backupsDirectory . '/notes.txt',
            $this->backupsDirectory . '/20261207T010203.000000Z-unknown-1maps.json.enc',
            $this->backupsDirectory . '/x.json.enc',
            $this->backupsDirectory . '/.tmp-' . bin2hex(random_bytes(16)),
        ];
        foreach ($foreignFilePaths as $foreignFilePath) {
            file_put_contents($foreignFilePath, 'foreign');
        }

        $this->writeBackup($store, '[2]', ConfigurationBackupReason::Modification, 1);
        $this->writeBackup($store, '[3]', ConfigurationBackupReason::Modification, 1);
        [$fourthBackup, $deletedBackups] = $store->runExclusively(static function () use ($store): array {
            $writtenBackup = $store->write('[4]', ConfigurationBackupReason::Modification, 1);

            return [$writtenBackup, $store->deleteAllButNewest(3)];
        });

        $this->assertEquals([$firstBackup], $deletedBackups);
        $listedBackupIds = $this->listBackupIds($store);
        $this->assertCount(3, $listedBackupIds);
        $this->assertSame($fourthBackup->id, $listedBackupIds[0]);
        $this->assertNotContains($firstBackup->id, $listedBackupIds);
        $this->assertFileDoesNotExist($this->backupFilePath($firstBackup->id));
        foreach ($foreignFilePaths as $foreignFilePath) {
            $this->assertFileExists($foreignFilePath);
        }

        $lockFilePaths = glob($this->backupsDirectory . '/sf.configuration-backup.*.lock');
        $this->assertIsArray($lockFilePaths);
        $this->assertCount(1, $lockFilePaths, 'The lock file is not in the backups directory.');
    }

    public function testTemporaryFileOlderThanOneHourIsRemovedByTheNextWrite(): void
    {
        $store = $this->createStore();
        $this->writeBackup($store, '[1]', ConfigurationBackupReason::Modification, 1);
        $oldTemporaryFilePath = $this->backupsDirectory . '/.tmp-' . bin2hex(random_bytes(16));
        $recentTemporaryFilePath = $this->backupsDirectory . '/.tmp-' . bin2hex(random_bytes(16));
        file_put_contents($oldTemporaryFilePath, 'interrupted');
        file_put_contents($recentTemporaryFilePath, 'in progress');
        touch($oldTemporaryFilePath, $this->clock->now()->getTimestamp() - 7200);
        touch($recentTemporaryFilePath, $this->clock->now()->getTimestamp() - 600);

        $this->writeBackup($store, '[2]', ConfigurationBackupReason::Modification, 1);

        $this->assertFileDoesNotExist($oldTemporaryFilePath);
        $this->assertFileExists($recentTemporaryFilePath);
    }

    public function testTemporaryFilesThatAreNotTheStoresOwnSurviveTheNextWrite(): void
    {
        $store = $this->createStore();
        $this->writeBackup($store, '[1]', ConfigurationBackupReason::Modification, 1);
        $userFilePath = $this->backupsDirectory . '/.tmp-perso';
        file_put_contents($userFilePath, 'mine');
        $ownNameDirectoryPath = $this->backupsDirectory . '/.tmp-' . bin2hex(random_bytes(16));
        mkdir($ownNameDirectoryPath);
        file_put_contents($ownNameDirectoryPath . '/inside.txt', 'mine too');
        $oldOwnNameFilePath = $this->backupsDirectory . '/.tmp-' . bin2hex(random_bytes(16));
        file_put_contents($oldOwnNameFilePath, 'interrupted');
        foreach ([$userFilePath, $ownNameDirectoryPath, $oldOwnNameFilePath] as $oldPath) {
            touch($oldPath, $this->clock->now()->getTimestamp() - 7200);
        }

        $this->writeBackup($store, '[2]', ConfigurationBackupReason::Modification, 1);

        $this->assertFileExists($userFilePath);
        $this->assertFileExists($ownNameDirectoryPath . '/inside.txt');
        $this->assertFileDoesNotExist($oldOwnNameFilePath);
    }

    public function testTemporaryFileNameIsRecognizedOnlyWhenItIsExactlyThePrefixAndThirtyTwoLowercaseHexCharacters(): void
    {
        $ownerOnlyFileWriter = new OwnerOnlyFileWriter(new Filesystem());
        $hexadecimalPart = bin2hex(random_bytes(16));

        $this->assertTrue($ownerOnlyFileWriter->isTemporaryFileName('.tmp-' . $hexadecimalPart, '.tmp-'));
        $this->assertFalse($ownerOnlyFileWriter->isTemporaryFileName('.tmp-perso', '.tmp-'));
        $this->assertFalse($ownerOnlyFileWriter->isTemporaryFileName('.tmp-' . substr($hexadecimalPart, 1), '.tmp-'));
        $this->assertFalse($ownerOnlyFileWriter->isTemporaryFileName('.tmp-' . $hexadecimalPart . '0', '.tmp-'));
        $this->assertFalse($ownerOnlyFileWriter->isTemporaryFileName('.tmp-' . str_repeat('AB', 16), '.tmp-'));
        $this->assertFalse($ownerOnlyFileWriter->isTemporaryFileName('.tmp-' . $hexadecimalPart . "\n", '.tmp-'));
        $this->assertFalse($ownerOnlyFileWriter->isTemporaryFileName('other-' . $hexadecimalPart, '.tmp-'));
    }

    #[Group('slow')]
    public function testExclusiveOperationGivesUpAfterFiveSecondsWhileAnotherProcessHoldsTheLock(): void
    {
        $store = $this->createStore();
        mkdir($this->backupsDirectory, 0o700);
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->backupsDirectory, ConfigurationBackupStore::CONFIGURATION_BACKUP_LOCK_NAME);
        $operationRan = false;
        $startedAt = $this->clock->now();

        try {
            $store->runExclusively(static function () use (&$operationRan): void {
                $operationRan = true;
            });
            $this->fail('The lock held by another process was not reported.');
        } catch (LockConflictedException $exception) {
            $this->assertStringNotContainsString($this->backupsDirectory, $exception->getMessage());
        } finally {
            $lockHolderProcess->stop(0);
        }

        $this->assertFalse($operationRan);
        $waitedMicroseconds = (int) $this->clock->now()->format('Uu') - (int) $startedAt->format('Uu');
        $this->assertSame(5_000_000, $waitedMicroseconds);
    }

    public function testFailedWriteLeavesNoTemporaryFile(): void
    {
        $store = $this->createStore();
        mkdir($this->backupsDirectory, 0o700);
        mkdir($this->backupFilePath(self::BACKUP_ID_AT_MOCKED_NOW));

        try {
            $this->writeBackup($store, '[1]', ConfigurationBackupReason::Manual, 1);
            $this->fail('A write onto an existing path must fail.');
        } catch (IOException) {
        }

        $this->assertSame([], glob($this->backupsDirectory . '/.tmp-*'));
    }

    public function testBackupsDirectoryThatIsARegularFileFailsWithAnIoException(): void
    {
        file_put_contents($this->backupsDirectory, 'not a directory');

        $this->expectException(IOException::class);

        $this->writeBackup($this->createStore(), '[1]', ConfigurationBackupReason::Manual, 1);
    }

    public function testAlteredBackupCannotBeDecrypted(): void
    {
        $writtenBackup = $this->writeBackup($this->createStore(), $this->buildConfigurationJsonWithSecret(), ConfigurationBackupReason::Manual, 1);
        $backupFilePath = $this->backupFilePath($writtenBackup->id);
        $encryptedContents = file_get_contents($backupFilePath);
        $this->assertIsString($encryptedContents);
        $encryptedContents[-1] = chr(ord($encryptedContents[-1]) ^ 0x01);
        file_put_contents($backupFilePath, $encryptedContents);

        $this->expectException(UnreadableConfigurationBackupException::class);
        $this->expectExceptionMessage(sprintf('Configuration backup "%s" cannot be decrypted', $writtenBackup->id));

        $this->createStore()->readDecryptedContents($writtenBackup->id);
    }

    public function testBackupEncryptedWithAnotherKeyCannotBeDecrypted(): void
    {
        $writtenBackup = $this->writeBackup($this->createStore(), $this->buildConfigurationJsonWithSecret(), ConfigurationBackupReason::Manual, 1);

        self::ensureKernelShutdown();
        $this->replaceEncryptionKeyEnvironmentValue(self::ANOTHER_VALID_ENCRYPTION_KEY);
        self::bootKernel();

        try {
            $this->createStore()->readDecryptedContents($writtenBackup->id);
            $this->fail('A backup encrypted with another key must not be read.');
        } catch (UnreadableConfigurationBackupException $exception) {
            $this->assertStringContainsString('cannot be decrypted', $exception->getMessage());
            $this->assertStringNotContainsString($this->dataDirectory, $exception->getMessage());
        }
    }

    #[DataProvider('forgedBackupIdProvider')]
    public function testForgedIdIsNeitherListedFoundReadNorDeleted(string $forgedBackupId): void
    {
        $store = $this->createStore();
        $this->writeBackup($store, '[1]', ConfigurationBackupReason::Manual, 1);
        $fileOutsideBackupsPath = $this->dataDirectory . '/x.json.enc';
        file_put_contents($fileOutsideBackupsPath, 'kept');
        $forgedBackupFilePath = null;
        if ('' !== $forgedBackupId && !str_contains($forgedBackupId, '/')) {
            $forgedBackupFilePath = $this->backupFilePath($forgedBackupId);
            file_put_contents($forgedBackupFilePath, 'kept');
        }

        $this->assertSame([self::BACKUP_ID_AT_MOCKED_NOW], $this->listBackupIds($store));
        $this->assertNull($store->find($forgedBackupId));
        $this->assertFalse($store->delete($forgedBackupId));
        try {
            $store->readDecryptedContents($forgedBackupId);
            $this->fail('A forged id must not be read.');
        } catch (UnreadableConfigurationBackupException $exception) {
            $this->assertStringContainsString('does not exist', $exception->getMessage());
        }

        $this->assertFileExists($fileOutsideBackupsPath);
        if (null !== $forgedBackupFilePath) {
            $this->assertFileExists($forgedBackupFilePath);
        }
        $this->assertFileExists($this->backupFilePath(self::BACKUP_ID_AT_MOCKED_NOW));
    }

    #[DataProvider('forgedBackupIdProvider')]
    public function testForgedIdIsNeitherParsedFromAFileNameNorReadAsStored(string $forgedBackupId): void
    {
        $store = $this->createStore();
        $this->writeBackup($store, '[1]', ConfigurationBackupReason::Manual, 1);

        $this->assertNull($store->parseBackupFileName($store->buildBackupFileName($forgedBackupId)));
        try {
            $store->readEncryptedContents($forgedBackupId);
            $this->fail('A forged id must not be read.');
        } catch (UnreadableConfigurationBackupException $exception) {
            $this->assertStringContainsString('does not exist', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forgedBackupIdProvider(): iterable
    {
        yield 'parent directory' => ['../x'];
        yield 'absolute path' => ['/etc/passwd'];
        yield 'empty' => [''];
        yield 'valid id with a trailing new line' => [self::BACKUP_ID_AT_MOCKED_NOW . "\n"];
        yield 'upper case' => [strtoupper(self::BACKUP_ID_AT_MOCKED_NOW)];
        yield 'unknown reason' => ['20261207T090000.000000Z-unknown-1maps'];
        yield 'date that does not exist' => ['20261340T090000.000000Z-manual-1maps'];
    }

    public function testDeletedBackupIsGone(): void
    {
        $store = $this->createStore();
        $writtenBackup = $this->writeBackup($store, '[1]', ConfigurationBackupReason::Manual, 1);

        $this->assertTrue($store->delete($writtenBackup->id));

        $this->assertFileDoesNotExist($this->backupFilePath($writtenBackup->id));
        $this->assertSame([], $store->list());
        $this->assertNull($store->find($writtenBackup->id));
        $this->assertFalse($store->delete($writtenBackup->id));
    }

    public function testTwoWritesAtTheSameTimeKeepTheirOrder(): void
    {
        $store = $this->createStore();

        $firstBackup = $this->writeBackup($store, '[1]', ConfigurationBackupReason::Modification, 1);
        $secondBackup = $this->writeBackup($store, '[2]', ConfigurationBackupReason::Modification, 1);

        $this->assertSame('20261207T090000.000001Z-modification-1maps', $secondBackup->id);
        $this->assertGreaterThan($firstBackup->createdAt, $secondBackup->createdAt);
        $this->assertSame([$secondBackup->id, $firstBackup->id], $this->listBackupIds($store));
    }

    public function testClockGoingBackStillGivesANewestBackup(): void
    {
        $store = $this->createStore();
        $firstBackup = $this->writeBackup($store, '[1]', ConfigurationBackupReason::Modification, 1);

        $this->clock->modify('-1 hour');
        $secondBackup = $this->writeBackup($store, '[2]', ConfigurationBackupReason::Modification, 1);

        $this->assertSame('20261207T090000.000001Z-modification-1maps', $secondBackup->id);
        $this->assertSame([$secondBackup->id, $firstBackup->id], $this->listBackupIds($store));
    }

    public function testBackupIsNamedInUtcWhateverTheClockTimeZone(): void
    {
        $this->clock = new MockClock('2026-12-07 10:00:00', 'Europe/Paris');

        $writtenBackup = $this->writeBackup($this->createStore(), '[1]', ConfigurationBackupReason::Manual, 1);

        $this->assertSame(self::BACKUP_ID_AT_MOCKED_NOW, $writtenBackup->id);
        $this->assertSame('07/12/2026 10:00:00', $writtenBackup->formatCreatedAt(new DateTimeZone('Europe/Paris')));
    }

    public function testListSkipsAFileRemovedWhileListing(): void
    {
        $store = $this->createStore();
        $writtenBackup = $this->writeBackup($store, '[1]', ConfigurationBackupReason::Manual, 1);
        // A dangling link stands for a file that glob() returned and that is gone before filesize().
        symlink($this->dataDirectory . '/removed.json.enc', $this->backupFilePath('20261207T100000.000000Z-manual-1maps'));

        $this->assertSame([$writtenBackup->id], $this->listBackupIds($store));
    }

    public function testMissingBackupsDirectoryListsNothing(): void
    {
        $this->assertSame([], $this->createStore()->list());
        $this->assertDirectoryDoesNotExist($this->backupsDirectory);
    }

    public function testOperationRunsWhileTheLockIsHeld(): void
    {
        $store = $this->createStore();

        $lockWasFreeDuringOperation = $store->runExclusively(function (): bool {
            $competingLock = (new LockFactory(new FlockStore($this->backupsDirectory)))->createLock(ConfigurationBackupStore::CONFIGURATION_BACKUP_LOCK_NAME);

            return $competingLock->acquire(false);
        });

        $this->assertFalse($lockWasFreeDuringOperation);
        $lockAfterOperation = (new LockFactory(new FlockStore($this->backupsDirectory)))->createLock(ConfigurationBackupStore::CONFIGURATION_BACKUP_LOCK_NAME);
        $this->assertTrue($lockAfterOperation->acquire(false));
        $lockAfterOperation->release();
    }

    public function testFileNameOfAWrittenBackupGivesItsId(): void
    {
        $store = $this->createStore();
        $writtenBackup = $this->writeBackup($store, '[1]', ConfigurationBackupReason::BeforeRestore, 3);

        $this->assertSame($writtenBackup->id, $store->parseBackupFileName(basename($this->backupFilePath($writtenBackup->id))));
    }

    public function testFileNamesTheStoreDoesNotWriteGiveNoId(): void
    {
        $store = $this->createStore();
        $this->writeBackup($store, '[1]', ConfigurationBackupReason::Manual, 1);
        $store->runWhileSynchronizingDestinations(static function (): void {
        }, true);
        $lockFilePaths = glob($this->backupsDirectory . '/sf.*.lock');
        $this->assertIsArray($lockFilePaths);
        $this->assertCount(2, $lockFilePaths);

        $foreignFileNames = [
            'notes.txt',
            '.tmp-' . bin2hex(random_bytes(16)),
            self::BACKUP_ID_AT_MOCKED_NOW,
            self::BACKUP_ID_AT_MOCKED_NOW . '.json',
            self::BACKUP_ID_AT_MOCKED_NOW . '.json.enc.tmp',
            ...array_map(basename(...), $lockFilePaths),
        ];
        foreach ($foreignFileNames as $foreignFileName) {
            $this->assertNull($store->parseBackupFileName($foreignFileName), sprintf('"%s" is taken for a backup.', $foreignFileName));
        }
    }

    public function testBackupIsReadAsStored(): void
    {
        $store = $this->createStore();
        $writtenBackup = $this->writeBackup($store, $this->buildConfigurationJsonWithSecret(), ConfigurationBackupReason::Manual, 1);

        $encryptedContents = $store->readEncryptedContents($writtenBackup->id);

        // assertSame() would print the whole binary file on failure.
        $this->assertTrue(file_get_contents($this->backupFilePath($writtenBackup->id)) === $encryptedContents, 'The bytes read differ from the stored file.');
        $this->assertSame($writtenBackup->sizeInBytes, strlen($encryptedContents));
    }

    public function testMissingBackupIsNotReadAsStored(): void
    {
        $this->expectException(UnreadableConfigurationBackupException::class);
        $this->expectExceptionMessage(sprintf('Configuration backup "%s" does not exist.', self::BACKUP_ID_AT_MOCKED_NOW));

        $this->createStore()->readEncryptedContents(self::BACKUP_ID_AT_MOCKED_NOW);
    }

    public function testDestinationSynchronizationHoldsItsOwnLockWithoutBlockingSaves(): void
    {
        $store = $this->createStore();

        $operationRan = $store->runWhileSynchronizingDestinations(function () use ($store): void {
            $lockFactory = new LockFactory(new FlockStore($this->backupsDirectory));
            $competingSynchronizationLock = $lockFactory->createLock(ConfigurationBackupStore::DESTINATION_SYNCHRONIZATION_LOCK_NAME);
            $this->assertFalse($competingSynchronizationLock->acquire(false), 'The synchronization lock is free during the operation.');
            // Checked without waiting first: a save sharing the synchronization lock would wait forever.
            $saveLock = $lockFactory->createLock(ConfigurationBackupStore::CONFIGURATION_BACKUP_LOCK_NAME);
            $this->assertTrue($saveLock->acquire(false), 'The synchronization holds the save lock.');
            $saveLock->release();

            $this->writeBackup($store, '[1]', ConfigurationBackupReason::Manual, 1);
        }, true);

        $this->assertTrue($operationRan);
        $this->assertSame([self::BACKUP_ID_AT_MOCKED_NOW], $this->listBackupIds($store));
        $this->assertSame(0o700, fileperms($this->backupsDirectory) & 0o777);
        $lockAfterOperation = (new LockFactory(new FlockStore($this->backupsDirectory)))->createLock(ConfigurationBackupStore::DESTINATION_SYNCHRONIZATION_LOCK_NAME);
        $this->assertTrue($lockAfterOperation->acquire(false));
        $lockAfterOperation->release();
    }

    #[Group('slow')]
    public function testDestinationSynchronizationThatDoesNotWaitIsSkippedWhileAnotherProcessHoldsTheLock(): void
    {
        $store = $this->createStore();
        mkdir($this->backupsDirectory, 0o700);
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->backupsDirectory, ConfigurationBackupStore::DESTINATION_SYNCHRONIZATION_LOCK_NAME);
        $operationRunCount = 0;
        $countOperationRun = static function () use (&$operationRunCount): void {
            ++$operationRunCount;
        };

        try {
            $operationRanWhileHeld = $store->runWhileSynchronizingDestinations($countOperationRun, false);
        } finally {
            $lockHolderProcess->stop(0);
        }
        $operationRanOnceReleased = $store->runWhileSynchronizingDestinations($countOperationRun, false);

        $this->assertFalse($operationRanWhileHeld);
        $this->assertTrue($operationRanOnceReleased);
        $this->assertSame(1, $operationRunCount);
    }

    /**
     * The store has no consumer yet, so the container removes it: build it from its dependencies.
     */
    private function createStore(): ConfigurationBackupStore
    {
        $container = static::getContainer();
        $fileEncrypter = $container->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);
        $geolocDataDirectory = $container->get(GeolocDataDirectory::class);
        $this->assertInstanceOf(GeolocDataDirectory::class, $geolocDataDirectory);

        return new ConfigurationBackupStore(
            $fileEncrypter,
            new Filesystem(),
            new OwnerOnlyFileWriter(new Filesystem()),
            $this->clock,
            static fn (): GeolocDataDirectory => $geolocDataDirectory,
        );
    }

    private function writeBackup(ConfigurationBackupStore $store, string $plainConfigurationJson, ConfigurationBackupReason $reason, int $mapCount): ConfigurationBackup
    {
        return $store->runExclusively(static fn (): ConfigurationBackup => $store->write($plainConfigurationJson, $reason, $mapCount));
    }

    /**
     * @return list<string>
     */
    private function listBackupIds(ConfigurationBackupStore $store): array
    {
        return array_map(static fn (ConfigurationBackup $backup): string => $backup->id, $store->list());
    }

    private function buildConfigurationJsonWithSecret(): string
    {
        return json_encode(
            [['mapName' => 'delivery_van', 'objects' => [['name' => 'Van', 'url' => 'https://api.example.com/van', 'query_params' => ['api_key' => self::SECRET_MARKER]]]]],
            JSON_THROW_ON_ERROR,
        );
    }

    private function backupFilePath(string $backupId): string
    {
        return $this->backupsDirectory . '/' . $backupId . '.json.enc';
    }
}
