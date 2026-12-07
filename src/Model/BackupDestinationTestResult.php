<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\BackupDestinationFailure;

final readonly class BackupDestinationTestResult
{
    private function __construct(
        public ?BackupDestinationFailure $failure,
    ) {
    }

    public static function succeeded(): self
    {
        return new self(null);
    }

    public static function failed(BackupDestinationFailure $failure): self
    {
        return new self($failure);
    }

    public function isSuccessful(): bool
    {
        return null === $this->failure;
    }

    public function describeInFrench(): string
    {
        if (null === $this->failure) {
            return 'La destination répond : un fichier témoin a été écrit, listé puis supprimé.';
        }

        return $this->failure->describeInFrench();
    }
}
