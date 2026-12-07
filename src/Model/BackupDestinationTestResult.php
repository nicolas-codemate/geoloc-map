<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationFailure;
use App\Enum\BackupDestinationType;

final readonly class BackupDestinationTestResult
{
    private function __construct(
        public BackupDestinationType $type,
        public ?BackupDestinationFailure $failure,
    ) {
    }

    public static function succeeded(BackupDestinationType $type): self
    {
        return new self($type, null);
    }

    public static function failed(BackupDestinationType $type, BackupDestinationFailure $failure): self
    {
        return new self($type, $failure);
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

        return $this->failure->describeInFrench();
    }
}
