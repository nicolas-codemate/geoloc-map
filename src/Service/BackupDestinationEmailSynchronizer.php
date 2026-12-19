<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationFailure;
use App\Exception\BackupDestinationTimeBudgetSpentException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationStatus;
use App\Model\BackupDestinationSynchronizationResult;
use App\Model\EmailRecipientDeliveryStatus;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Throwable;

/**
 * Sends each new backup to an e-mail destination, one e-mail per backup and per recipient, with no rotation.
 * Keeps the id of the last backup sent to each recipient in the status file.
 */
#[WithMonologChannel('backup_destination')]
final readonly class BackupDestinationEmailSynchronizer implements BackupDestinationTypeSynchronizerInterface
{
    public function __construct(
        private ConfigurationBackupStore $configurationBackupStore,
        private BackupEmailRecipientLoop $backupEmailRecipientLoop,
        private BackupDestinationAttemptRecorder $backupDestinationAttemptRecorder,
        private BackupEmailSender $backupEmailSender,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Sends, one e-mail per recipient, the backups each recipient has not received yet, and saves the id of each one at once:
     * a stop or a crash after a delivery never sends the same e-mail twice. A recipient with no id saved yet receives the newest backup only,
     * or every backup from the first one the sending server refused it.
     * The recipients are served from the least behind to the most behind, each one oldest first: a corrected address catching up on what it missed
     * cannot spend the time budget before the others receive the newest backup.
     * A backup rotated away since the listing is no longer sent.
     * A refusal of one recipient by the sending server stops that recipient for the run, not the others, and fails the destination at the end of the run.
     * Any other failure stops the destination at once, so the saved ids only move over a contiguous run of backups.
     */
    public function synchronizeDuringPass(
        BackupDestination $destination,
        BackupDestinationSynchronizationRun $run,
        array $localBackupsById,
    ): BackupDestinationSynchronizationResult {
        $statusesOfRun = $run->statusesOfRun;
        $timeBudget = $run->timeBudget;
        $describedDestination = $destination->describe();
        $newestBackupId = (string) array_key_first($localBackupsById);
        $localBackupsOldestFirst = array_reverse($localBackupsById);
        $encryptedContentsByBackupId = [];
        $firstRefusal = null;
        $backupBeingSentId = '';
        $sentCount = 0;

        try {
            $this->backupEmailRecipientLoop->sendToEachRecipient(
                $this->orderRecipientAddressesLeastBehindFirst($destination, $statusesOfRun),
                function (string $recipientAddress) use ($destination, $statusesOfRun, $timeBudget, $describedDestination, $newestBackupId, $localBackupsOldestFirst, &$encryptedContentsByBackupId, &$backupBeingSentId, &$sentCount): void {
                    foreach ($localBackupsOldestFirst as $backupToSend) {
                        $recipientStatus = $this->findRecipientStatus($statusesOfRun, $describedDestination, $recipientAddress);
                        if (!$recipientStatus->isDueBackup($backupToSend->id, $newestBackupId)) {
                            continue;
                        }

                        $timeBudget->assertLeftAt($this->clock->now());

                        if (!array_key_exists($backupToSend->id, $encryptedContentsByBackupId)) {
                            $encryptedContentsByBackupId[$backupToSend->id] = $this->configurationBackupStore->readEncryptedContentsUnlessDeleted($backupToSend->id);
                        }
                        $encryptedContents = $encryptedContentsByBackupId[$backupToSend->id];
                        if (null === $encryptedContents) {
                            continue;
                        }

                        $backupBeingSentId = $backupToSend->id;
                        $this->backupEmailSender->sendBackup($destination, $recipientAddress, $backupToSend, $encryptedContents, $timeBudget);

                        ++$sentCount;

                        $this->saveRecipientStatus($statusesOfRun, $describedDestination, $recipientAddress, $recipientStatus->withDeliveredBackup($backupToSend->id));
                    }
                },
                function (string $recipientAddress, Throwable $refusal, BackupDestinationFailure $failure) use ($statusesOfRun, $describedDestination, &$backupBeingSentId, &$firstRefusal): void {
                    $this->logger->error(sprintf(
                        'Backup destination "%s": %s',
                        $describedDestination,
                        BackupEmailRecipientLoop::describeRecipientRefusalForLog($recipientAddress, $failure, $refusal),
                    ));

                    $recipientStatus = $this->findRecipientStatus($statusesOfRun, $describedDestination, $recipientAddress);
                    $this->saveRecipientStatus($statusesOfRun, $describedDestination, $recipientAddress, $recipientStatus->withRefusal($this->clock->now(), $backupBeingSentId));
                    $firstRefusal ??= $refusal;
                },
            );
        } catch (BackupDestinationTimeBudgetSpentException $exception) {
            $this->backupDestinationAttemptRecorder->logTimeBudgetSpent($describedDestination, $exception->timeBudget);

            if (null === $firstRefusal) {
                return $this->backupDestinationAttemptRecorder->recordStoppedByTimeBudget($describedDestination, $statusesOfRun, $sentCount, 0);
            }
        } catch (Throwable $exception) {
            return $this->backupDestinationAttemptRecorder->recordFailure($describedDestination, $statusesOfRun, $exception, $sentCount, 0);
        }

        if (null !== $firstRefusal) {
            return $this->backupDestinationAttemptRecorder->recordFailure($describedDestination, $statusesOfRun, $firstRefusal, $sentCount, 0);
        }

        $this->logger->info(sprintf('Backup destination "%s": %d e-mails sent', $describedDestination, $sentCount));

        return BackupDestinationSynchronizationResult::succeeded($describedDestination, $sentCount, 0);
    }

    /**
     * usort() keeps the configuration order between recipients equally behind.
     *
     * @return list<string>
     */
    private function orderRecipientAddressesLeastBehindFirst(BackupDestination $destination, BackupDestinationStatusesOfRun $statusesOfRun): array
    {
        $describedDestination = $destination->describe();
        $orderedRecipientAddresses = $destination->getEmailRecipientAddresses();

        usort(
            $orderedRecipientAddresses,
            function (string $firstRecipientAddress, string $secondRecipientAddress) use ($statusesOfRun, $describedDestination): int {
                $firstRecipientStatus = $this->findRecipientStatus($statusesOfRun, $describedDestination, $firstRecipientAddress);
                $secondRecipientStatus = $this->findRecipientStatus($statusesOfRun, $describedDestination, $secondRecipientAddress);

                return $secondRecipientStatus->compareStart($firstRecipientStatus);
            },
        );

        return $orderedRecipientAddresses;
    }

    private function findRecipientStatus(BackupDestinationStatusesOfRun $statusesOfRun, string $describedDestination, string $recipientAddress): EmailRecipientDeliveryStatus
    {
        $destinationStatus = $statusesOfRun->find($describedDestination);

        return $destinationStatus?->findRecipientStatus($recipientAddress) ?? EmailRecipientDeliveryStatus::neverSent();
    }

    private function saveRecipientStatus(
        BackupDestinationStatusesOfRun $statusesOfRun,
        string $describedDestination,
        string $recipientAddress,
        EmailRecipientDeliveryStatus $recipientStatus,
    ): void {
        $destinationStatus = $statusesOfRun->find($describedDestination) ?? BackupDestinationStatus::neverAttempted();

        $this->backupDestinationAttemptRecorder->saveStatus($statusesOfRun, $describedDestination, $destinationStatus->withRecipientStatus($recipientAddress, $recipientStatus));
    }
}
