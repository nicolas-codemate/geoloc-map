<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationFailureScope;
use App\Security\ThrowableLogDescriber;
use Closure;
use Throwable;

/**
 * Runs an action for each recipient of an e-mail destination: a recipient refused by the sending server does not stop the other recipients, any other failure does.
 */
final readonly class BackupEmailRecipientLoop
{
    public function __construct(
        private BackupDestinationFailureClassifier $backupDestinationFailureClassifier,
    ) {
    }

    /**
     * @param list<string> $recipientAddresses
     * @param Closure(string): void $sendToRecipient
     * @param Closure(string, Throwable, BackupDestinationFailure): void $handleRecipientRefusal
     *
     * @throws Throwable
     */
    public function sendToEachRecipient(array $recipientAddresses, Closure $sendToRecipient, Closure $handleRecipientRefusal): void
    {
        foreach ($recipientAddresses as $recipientAddress) {
            try {
                $sendToRecipient($recipientAddress);
            } catch (Throwable $exception) {
                $failure = $this->backupDestinationFailureClassifier->classify($exception);

                match ($failure->scope()) {
                    BackupDestinationFailureScope::Recipient => $handleRecipientRefusal($recipientAddress, $exception, $failure),
                    BackupDestinationFailureScope::Backup,
                    BackupDestinationFailureScope::Destination => throw $exception,
                };
            }
        }
    }

    /**
     * For example "recipient "a-typo@example.org" refused: recipient_rejected (...; smtp code 550)".
     */
    public static function describeRecipientRefusalForLog(string $recipientAddress, BackupDestinationFailure $failure, Throwable $refusal): string
    {
        return sprintf('recipient "%s" refused: %s (%s)', $recipientAddress, $failure->value, ThrowableLogDescriber::describe($refusal));
    }
}
