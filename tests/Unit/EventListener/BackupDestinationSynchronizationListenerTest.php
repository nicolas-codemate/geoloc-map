<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\EventListener\BackupDestinationSynchronizationListener;
use App\Service\BackupDestinationFailureClassifier;
use App\Service\BackupDestinationFilesystemAdapterFactoryInterface;
use App\Service\BackupDestinationRootDirectoryChecker;
use App\Service\BackupDestinationStatusStore;
use App\Service\BackupDestinationSynchronizationRequest;
use App\Service\BackupDestinationSynchronizer;
use App\Service\ConfigurationBackupRetentionCount;
use App\Service\ConfigurationBackupStore;
use App\Service\ConfiguredBackupDestinations;
use App\Service\FileEncrypter;
use App\Service\GeolocDataDirectory;
use App\Service\OwnerOnlyFileWriter;
use Closure;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;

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

        $listener->synchronizeAfterTheResponse();
        $listener->synchronizeAfterTheCommand();

        $this->assertSame(0, $this->synchronizerProviderCallCount);
        $this->assertSame([], $this->logger->cleanLogs());
    }

    public function testARequestRunsOneSynchronizationAfterTheResponseAndIsCleared(): void
    {
        $listener = $this->createListener($this->createCountingSynchronizerProvider());
        $this->backupDestinationSynchronizationRequest->markAsRequested();

        $listener->synchronizeAfterTheResponse();
        $listener->synchronizeAfterTheResponse();

        $this->assertSame(1, $this->synchronizerProviderCallCount);
        $this->assertFalse($this->backupDestinationSynchronizationRequest->takeRequest());
    }

    public function testARequestRunsOneSynchronizationAfterTheCommandAndIsCleared(): void
    {
        $listener = $this->createListener($this->createCountingSynchronizerProvider());
        $this->backupDestinationSynchronizationRequest->markAsRequested();

        $listener->synchronizeAfterTheCommand();
        $listener->synchronizeAfterTheCommand();

        $this->assertSame(1, $this->synchronizerProviderCallCount);
        $this->assertFalse($this->backupDestinationSynchronizationRequest->takeRequest());
    }

    public function testASynchronizerThatCannotBeBuiltIsLoggedWithoutThrowing(): void
    {
        $listener = $this->createListener(static fn (): BackupDestinationSynchronizer => throw new RuntimeException('sftp://user:secret@backup.example.com'));
        $this->backupDestinationSynchronizationRequest->markAsRequested();

        $listener->synchronizeAfterTheResponse();

        $this->assertSame(
            [[LogLevel::ERROR, 'Backup destinations: the synchronization after the recording failed (RuntimeException)', []]],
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
        $synchronizerWithoutDestination = new BackupDestinationSynchronizer(
            static fn (): ConfiguredBackupDestinations => new ConfiguredBackupDestinations(''),
            new ConfigurationBackupStore(
                new FileEncrypter($this->createStub(EnvelopeEncrypterInterface::class), $this->createStub(EnvelopeDecrypterInterface::class), new Filesystem()),
                new Filesystem(),
                new OwnerOnlyFileWriter(new Filesystem()),
                new MockClock(),
                $unusedGeolocDataDirectoryProvider,
            ),
            new ConfigurationBackupRetentionCount('30'),
            $this->createStub(BackupDestinationFilesystemAdapterFactoryInterface::class),
            new BackupDestinationRootDirectoryChecker(),
            new BackupDestinationFailureClassifier(),
            new BackupDestinationStatusStore(new Filesystem(), new OwnerOnlyFileWriter(new Filesystem()), $unusedGeolocDataDirectoryProvider),
            new MockClock(),
            $this->logger,
        );

        return function () use ($synchronizerWithoutDestination): BackupDestinationSynchronizer {
            ++$this->synchronizerProviderCallCount;

            return $synchronizerWithoutDestination;
        };
    }
}
