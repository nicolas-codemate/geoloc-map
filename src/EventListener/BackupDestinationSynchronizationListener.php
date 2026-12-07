<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Enum\BackupDestinationSynchronizationTrigger;
use App\Service\BackupDestinationSynchronizationRequest;
use App\Service\BackupDestinationSynchronizer;
use Closure;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Sends the snapshots to the backup destinations once the response is sent or the command has finished, when a recording asked for it.
 */
#[WithMonologChannel('backup_destination')]
final readonly class BackupDestinationSynchronizationListener
{
    /**
     * @param Closure(): BackupDestinationSynchronizer $backupDestinationSynchronizerProvider
     */
    public function __construct(
        private BackupDestinationSynchronizationRequest $backupDestinationSynchronizationRequest,
        #[AutowireServiceClosure(BackupDestinationSynchronizer::class)]
        private Closure $backupDestinationSynchronizerProvider,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(KernelEvents::TERMINATE)]
    public function synchronizeAfterTheResponse(): void
    {
        $this->synchronizeWhenRequested();
    }

    #[AsEventListener(ConsoleEvents::TERMINATE)]
    public function synchronizeAfterTheCommand(): void
    {
        $this->synchronizeWhenRequested();
    }

    /**
     * Never throws: an exception on kernel.terminate stops the FrankenPHP worker, and one on console.terminate fails a command of the entrypoint.
     */
    private function synchronizeWhenRequested(): void
    {
        if (!$this->backupDestinationSynchronizationRequest->takeRequest()) {
            return;
        }

        try {
            ($this->backupDestinationSynchronizerProvider)()->synchronize(BackupDestinationSynchronizationTrigger::AfterRecording);
        } catch (Throwable $exception) {
            $this->logger->error(sprintf('Backup destinations: the synchronization after the recording failed (%s)', $exception::class));
        }
    }
}
