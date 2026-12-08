<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationType;

final readonly class BackupDestinationTestResult
{
    /**
     * @param list<string> $refusedRecipientAddresses the recipients of an e-mail destination whose test e-mail the sending server refused
     */
    private function __construct(
        public BackupDestinationType $type,
        public ?BackupDestinationFailure $failure,
        public array $refusedRecipientAddresses,
    ) {
    }

    public static function succeeded(BackupDestinationType $type): self
    {
        return new self($type, null, []);
    }

    public static function failed(BackupDestinationType $type, BackupDestinationFailure $failure): self
    {
        return new self($type, $failure, []);
    }

    /**
     * @param non-empty-list<string> $refusedRecipientAddresses
     */
    public static function failedForRecipients(array $refusedRecipientAddresses): self
    {
        return new self(BackupDestinationType::Email, BackupDestinationFailure::RecipientRejected, $refusedRecipientAddresses);
    }

    public function isSuccessful(): bool
    {
        return null === $this->failure;
    }

    public function describeInFrench(): string
    {
        if (null === $this->failure) {
            return match ($this->type) {
                BackupDestinationType::Sftp, BackupDestinationType::S3 => 'La destination répond : un fichier témoin a été écrit, listé puis supprimé.',
                BackupDestinationType::Email => 'L\'e-mail de test a été accepté par le serveur d\'envoi : vérifiez qu\'il est arrivé chez chaque destinataire, indésirables compris.',
            };
        }

        if ([] === $this->refusedRecipientAddresses) {
            return $this->failure->describeInFrench();
        }

        $refusedRecipientsSentence = 1 === count($this->refusedRecipientAddresses)
            ? 'Destinataire refusé par le serveur d\'envoi : %s.'
            : 'Destinataires refusés par le serveur d\'envoi : %s.';

        return sprintf($refusedRecipientsSentence, implode(', ', $this->refusedRecipientAddresses)) . ' ' . $this->failure->describeInFrench();
    }
}
