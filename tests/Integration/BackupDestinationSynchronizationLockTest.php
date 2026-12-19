<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Enum\ConfigurationBackupReason;
use App\Model\ConfigurationBackup;
use App\Service\BackupDestinationSynchronizationLock;
use App\Service\ConfigurationBackupStore;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupsDirectoryLockHolderTrait;
use App\Tests\Support\ConfigurationBackupIdsTrait;
use App\Tests\Support\TemporarySqliteDatabaseTrait;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

class BackupDestinationSynchronizationLockTest extends KernelTestCase
{
    use BackupsDirectoryLockHolderTrait;
    use ConfigurationBackupIdsTrait;
    use TemporarySqliteDatabaseTrait;

    private const string MOCKED_NOW_IN_UTC = '2026-12-07 09:00:00';

    private const string BACKUP_ID_AT_MOCKED_NOW = '20261207T090000.000000Z-manual-1maps';

    private string $backupsDirectory;

    private MockClock $clock;

    private ConfigurationBackupStore $store;

    private BackupDestinationSynchronizationLock $synchronizationLock;

    protected function setUp(): void
    {
        $dataDirectory = $this->useTemporarySqliteDatabase('database');
        $this->backupsDirectory = $dataDirectory . '/backups';
        $this->clock = new MockClock(self::MOCKED_NOW_IN_UTC, 'UTC');
        self::bootKernel();

        $container = static::getContainer();
        $fileEncrypter = $container->get(FileEncrypter::class);
        $this->assertInstanceOf(FileEncrypter::class, $fileEncrypter);
        $geolocDataDirectory = $container->get(GeolocDataDirectory::class);
        $this->assertInstanceOf(GeolocDataDirectory::class, $geolocDataDirectory);

        $this->store = new ConfigurationBackupStore(
            $fileEncrypter,
            new Filesystem(),
            new OwnerOnlyFileWriter(new Filesystem()),
            $this->clock,
            static fn (): GeolocDataDirectory => $geolocDataDirectory,
        );
        $this->synchronizationLock = new BackupDestinationSynchronizationLock($this->store, $this->clock);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeTemporarySqliteDatabase();
    }

    public function testSynchronizationHoldsItsOwnLockWithoutBlockingSaves(): void
    {
        $operationRan = $this->synchronizationLock->runWhileHeld(function (): void {
            $lockFactory = new LockFactory(new FlockStore($this->backupsDirectory));
            $competingSynchronizationLock = $lockFactory->createLock(BackupDestinationSynchronizationLock::LOCK_NAME);
            $this->assertFalse($competingSynchronizationLock->acquire(false), 'The synchronization lock is free during the operation.');
            // Checked without waiting first: a save sharing the synchronization lock would wait for the whole synchronization.
            $saveLock = $lockFactory->createLock(ConfigurationBackupStore::CONFIGURATION_BACKUP_LOCK_NAME);
            $this->assertTrue($saveLock->acquire(false), 'The synchronization holds the save lock.');
            $saveLock->release();

            $this->store->runExclusively(fn (): ConfigurationBackup => $this->store->write('[1]', ConfigurationBackupReason::Manual, 1));
        }, 60);

        $this->assertTrue($operationRan);
        $this->assertSame([self::BACKUP_ID_AT_MOCKED_NOW], $this->listBackupIds($this->store));
        $this->assertSame(0o700, fileperms($this->backupsDirectory) & 0o777);
        $lockAfterOperation = (new LockFactory(new FlockStore($this->backupsDirectory)))->createLock(BackupDestinationSynchronizationLock::LOCK_NAME);
        $this->assertTrue($lockAfterOperation->acquire(false));
        $lockAfterOperation->release();
    }

    #[Group('slow')]
    public function testSynchronizationThatDoesNotWaitIsSkippedWhileAnotherProcessHoldsTheLock(): void
    {
        mkdir($this->backupsDirectory, 0o700);
        $lockHolderProcess = $this->startBackupsDirectoryLockHolderProcess($this->backupsDirectory, BackupDestinationSynchronizationLock::LOCK_NAME);
        $operationRunCount = 0;
        $countOperationRun = static function () use (&$operationRunCount): void {
            ++$operationRunCount;
        };
        $startedAt = $this->clock->now();

        try {
            $operationRanWhileHeld = $this->synchronizationLock->runWhileHeld($countOperationRun, 0);
        } finally {
            $lockHolderProcess->stop(0);
        }
        $operationRanOnceReleased = $this->synchronizationLock->runWhileHeld($countOperationRun, 0);

        $this->assertFalse($operationRanWhileHeld);
        $this->assertTrue($operationRanOnceReleased);
        $this->assertSame(1, $operationRunCount);
        $this->assertSame($startedAt->format('U.u'), $this->clock->now()->format('U.u'));
    }

    public function testSynchronizationThatWaitsRunsAtTheFirstPollAfterAnotherProcessReleasesTheLock(): void
    {
        mkdir($this->backupsDirectory, 0o700);
        $competingLock = (new LockFactory(new FlockStore($this->backupsDirectory)))->createLock(BackupDestinationSynchronizationLock::LOCK_NAME);
        $this->assertTrue($competingLock->acquire(false));
        $startedAt = $this->clock->now();
        $releaseAt = $startedAt->modify('+250 milliseconds');
        $clockThatReleasesTheCompetingLock = new class ($this->clock, static function (DateTimeImmutable $now) use ($competingLock, $releaseAt): void {
            if ($now >= $releaseAt && $competingLock->isAcquired()) {
                $competingLock->release();
            }
        }) implements ClockInterface {
            /**
             * @param Closure(DateTimeImmutable): void $runAfterEachSleep
             */
            public function __construct(private ClockInterface $mockedClock, private readonly Closure $runAfterEachSleep)
            {
            }

            public function now(): DateTimeImmutable
            {
                return $this->mockedClock->now();
            }

            public function sleep(float|int $seconds): void
            {
                $this->mockedClock->sleep($seconds);
                ($this->runAfterEachSleep)($this->mockedClock->now());
            }

            public function withTimeZone(DateTimeZone|string $timezone): static
            {
                $clockInTheTimeZone = clone $this;
                $clockInTheTimeZone->mockedClock = $this->mockedClock->withTimeZone($timezone);

                return $clockInTheTimeZone;
            }
        };
        $operationRunCount = 0;

        try {
            $operationRan = (new BackupDestinationSynchronizationLock($this->store, $clockThatReleasesTheCompetingLock))->runWhileHeld(static function () use (&$operationRunCount): void {
                ++$operationRunCount;
            }, 60);
        } finally {
            $competingLock->release();
        }

        $this->assertTrue($operationRan);
        $this->assertSame(1, $operationRunCount);
        $this->assertSame($startedAt->modify('+300 milliseconds')->format('U.u'), $this->clock->now()->format('U.u'));
    }

    public function testSynchronizationGivesUpAfterItsMaximumWaitWhenTheClocksGoBackDuringTheWait(): void
    {
        $clockInParisThirtySecondsBeforeTheClocksGoBack = new MockClock('2026-10-25 00:59:30', 'UTC')->withTimeZone('Europe/Paris');
        $this->assertSame('2026-10-25 02:59:30 +02:00', $clockInParisThirtySecondsBeforeTheClocksGoBack->now()->format('Y-m-d H:i:s P'));
        $synchronizationLock = new BackupDestinationSynchronizationLock($this->store, $clockInParisThirtySecondsBeforeTheClocksGoBack);
        mkdir($this->backupsDirectory, 0o700);
        $competingLock = (new LockFactory(new FlockStore($this->backupsDirectory)))->createLock(BackupDestinationSynchronizationLock::LOCK_NAME);
        $this->assertTrue($competingLock->acquire(false));
        $operationRunCount = 0;
        $startedAt = $clockInParisThirtySecondsBeforeTheClocksGoBack->now();

        try {
            $operationRan = $synchronizationLock->runWhileHeld(static function () use (&$operationRunCount): void {
                ++$operationRunCount;
            }, 60);
        } finally {
            $competingLock->release();
        }

        $this->assertFalse($operationRan);
        $this->assertSame(0, $operationRunCount);
        $this->assertSame(60, $clockInParisThirtySecondsBeforeTheClocksGoBack->now()->getTimestamp() - $startedAt->getTimestamp());
    }
}
