<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\EventListener\BackupDestinationSynchronizationListener;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\BackupDestinationStatusStore;
use App\Service\BackupDestinationSynchronizationRequest;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfiguredBackupDestinations;
use App\Service\DataDirectoryJsonFile;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use App\Tests\Support\BackupDestinationSynchronizerBuilder;
use App\Tests\Support\BackupEmailSenderBuilder;
use App\Tests\Support\ConfigurationBackupStoreBuilder;
use App\Tests\Support\ConfiguredBackupEmailDestinationBuilder;
use Closure;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;

class BackupDestinationSynchronizationListenerTest extends TestCase
{
    private BufferingLogger $logger;

    private BackupDestinationSynchronizationRequest $backupDestinationSynchronizationRequest;

    private int $synchronizerProviderCallCount = 0;

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
        $this->backupDestinationSynchronizationRequest = new BackupDestinationSynchronizationRequest();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
    }

    public function testNothingRunsWithoutARequest(): void
    {
        $listener = $this->createListener($this->createCountingSynchronizerProvider());

        $listener->synchronizeWhenRequested();

        $this->assertSame(0, $this->synchronizerProviderCallCount);
        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testARequestRunsOneSynchronizationAndIsCleared(): void
    {
        $listener = $this->createListener($this->createCountingSynchronizerProvider());
        $this->backupDestinationSynchronizationRequest->markAsRequested();

        $listener->synchronizeWhenRequested();
        $listener->synchronizeWhenRequested();

        $this->assertSame(1, $this->synchronizerProviderCallCount);
        $this->assertFalse($this->backupDestinationSynchronizationRequest->takeRequest());
    }

    public function testASynchronizerThatCannotBeBuiltIsLoggedWithoutThrowing(): void
    {
        $listener = $this->createListener(static fn (): BackupDestinationSynchronizer => throw new RuntimeException('sftp://user:secret@backup.example.com', previous: new LogicException('secret')));
        $this->backupDestinationSynchronizationRequest->markAsRequested();

        $listener->synchronizeWhenRequested();

        $this->assertSame(
            [[LogLevel::ERROR, 'Backup destinations: the synchronization after the recording failed (RuntimeException < LogicException)', []]],
            $this->logger->cleanLogs(),
        );
        $this->assertFalse($this->backupDestinationSynchronizationRequest->takeRequest());
    }

    /**
     * @param Closure(): BackupDestinationSynchronizer $backupDestinationSynchronizerProvider
     */
    private function createListener(Closure $backupDestinationSynchronizerProvider): BackupDestinationSynchronizationListener
    {
        return new BackupDestinationSynchronizationListener(
            $this->backupDestinationSynchronizationRequest,
            $backupDestinationSynchronizerProvider,
            $this->logger,
        );
    }

    /**
     * @return Closure(): BackupDestinationSynchronizer a synchronizer without any destination, which returns at once
     */
    private function createCountingSynchronizerProvider(): Closure
    {
        $unusedGeolocDataDirectoryProvider = static fn (): GeolocDataDirectory => throw new LogicException('No destination: the data directory is never read.');
        $unusedConfigurationBackupStore = ConfigurationBackupStoreBuilder::buildUnused();
        $synchronizerWithoutDestination = BackupDestinationSynchronizerBuilder::build(
            static fn (): ConfiguredBackupDestinations => new ConfiguredBackupDestinations('', ConfiguredBackupEmailDestinationBuilder::buildInactive()),
            $unusedConfigurationBackupStore,
            30,
            $this->createStub(BackupDestinationFilesystemAdapterFactoryInterface::class),
            new BackupDestinationStatusStore(new DataDirectoryJsonFile(new Filesystem(), new OwnerOnlyFileWriter(new Filesystem())), $unusedGeolocDataDirectoryProvider, $unusedConfigurationBackupStore),
            BackupEmailSenderBuilder::build($unusedConfigurationBackupStore, new MockClock()),
            new MockClock(),
            $this->logger,
        );

        return function () use ($synchronizerWithoutDestination): BackupDestinationSynchronizer {
            ++$this->synchronizerProviderCallCount;

            return $synchronizerWithoutDestination;
        };
    }
}
