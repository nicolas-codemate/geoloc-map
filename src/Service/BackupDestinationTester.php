<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationType;
use App\Exception\BackupDestinationCheckFailedException;
use App\Model\BackupDestination;
use App\Model\BackupDestinationTestResult;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes, lists and deletes a probe file on an SFTP or S3 destination (the operations of a send and of the remote
 * rotation), or sends a test e-mail without attachment to each recipient of an e-mail destination.
 */
#[WithMonologChannel('backup_destination')]
final readonly class BackupDestinationTester
{
    // Starts with a dot and never matches a snapshot name, so neither the remote rotation nor a restore ever sees it.
    private const string PROBE_FILE_NAME_PREFIX = '.geoloc-map-destination-test-';

    private const string PROBE_FILE_CONTENTS = "Test file written by geoloc-map. It is deleted at once: if it stays, the delete was refused and it can be removed by hand.\n";

    public function __construct(
        private BackupDestinationFilesystemAdapterFactoryInterface $backupDestinationFilesystemAdapterFactory,
        private BackupDestinationFailureClassifier $backupDestinationFailureClassifier,
        private BackupEmailSender $backupEmailSender,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Never throws: every failure, an unexpected one included, becomes a failed result.
     */
    public function test(BackupDestination $destination): BackupDestinationTestResult
    {
        try {
            $refusedRecipientAddresses = match ($destination->type) {
                BackupDestinationType::Sftp, BackupDestinationType::S3 => $this->probeRemoteDirectory($destination),
                BackupDestinationType::Email => $this->sendTestEmailToEachRecipient($destination),
            };
        } catch (Throwable $exception) {
            $failure = $this->backupDestinationFailureClassifier->classify($exception);
            $this->logger->info(sprintf(
                'Backup destination "%s" test: %s (%s)',
                $destination->describe(),
                $failure->value,
                $this->backupDestinationFailureClassifier->describeForLog($exception),
            ));

            return BackupDestinationTestResult::failed($destination->type, $failure);
        }

        if ([] !== $refusedRecipientAddresses) {
            $this->logger->info(sprintf('Backup destination "%s" test: %d recipients refused', $destination->describe(), count($refusedRecipientAddresses)));

            return BackupDestinationTestResult::failedForRecipients($refusedRecipientAddresses);
        }

        $this->logger->info(sprintf('Backup destination "%s" test: success', $destination->describe()));

        return BackupDestinationTestResult::succeeded($destination->type);
    }

    /**
     * @return list<string> no refused recipient
     *
     * @throws Throwable
     */
    private function probeRemoteDirectory(BackupDestination $destination): array
    {
        $this->writeListAndDeleteAProbeFile($destination);

        return [];
    }

    /**
     * Tries every recipient: a recipient refused by the sending server does not stop the test of the others, any other failure does.
     *
     * @return list<string> the recipients refused by the sending server
     *
     * @throws Throwable
     */
    private function sendTestEmailToEachRecipient(BackupDestination $destination): array
    {
        $refusedRecipientAddresses = [];
        foreach ($destination->getEmailRecipientAddresses() as $recipientAddress) {
            try {
                $this->backupEmailSender->sendTestEmail($destination, $recipientAddress);
            } catch (Throwable $exception) {
                $failure = $this->backupDestinationFailureClassifier->classify($exception);
                if (!$failure->concernsOneEmailRecipientOnly()) {
                    throw $exception;
                }

                $this->logger->info(sprintf(
                    'Backup destination "%s" test: recipient "%s" refused: %s (%s)',
                    $destination->describe(),
                    $recipientAddress,
                    $failure->value,
                    $this->backupDestinationFailureClassifier->describeForLog($exception),
                ));
                $refusedRecipientAddresses[] = $recipientAddress;
            }
        }

        return $refusedRecipientAddresses;
    }

    /**
     * @throws Throwable
     */
    private function writeListAndDeleteAProbeFile(BackupDestination $destination): void
    {
        $remoteDirectory = new BackupDestinationRemoteDirectory($destination, $this->backupDestinationFilesystemAdapterFactory);
        $probeFileName = self::PROBE_FILE_NAME_PREFIX . bin2hex(random_bytes(16));

        $remoteDirectory->writeFile($probeFileName, self::PROBE_FILE_CONTENTS);

        try {
            $remoteDirectory->confirmOperationsByListing([$probeFileName => strlen(self::PROBE_FILE_CONTENTS)], []);
        } catch (BackupDestinationCheckFailedException $exception) {
            $this->deleteProbeFileLeftBehind($remoteDirectory, $probeFileName);

            throw $exception;
        }

        $remoteDirectory->deleteFile($probeFileName);
        $remoteDirectory->confirmOperationsByListing([], [$probeFileName]);
    }

    /**
     * The test already failed: an error here would hide its cause.
     */
    private function deleteProbeFileLeftBehind(BackupDestinationRemoteDirectory $remoteDirectory, string $probeFileName): void
    {
        try {
            $remoteDirectory->deleteFile($probeFileName);
        } catch (Throwable) {
        }
    }
}
