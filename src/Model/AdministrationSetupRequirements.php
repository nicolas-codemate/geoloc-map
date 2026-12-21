<?php

declare(strict_types=1);

namespace App\Model;

use App\Enum\EncryptionKeySetupRequirement;

/**
 * What the setup page asks in the current state. It is kept in the session between the page and its submission.
 */
final readonly class AdministrationSetupRequirements
{
    public function __construct(
        public EncryptionKeySetupRequirement $encryptionKeyRequirement,
        public bool $asksPassword,
    ) {
    }

    public static function closed(): self
    {
        return new self(EncryptionKeySetupRequirement::NotNeeded, asksPassword: false);
    }

    public function isClosed(): bool
    {
        return EncryptionKeySetupRequirement::NotNeeded === $this->encryptionKeyRequirement && !$this->asksPassword;
    }

    public function equals(self $otherRequirements): bool
    {
        return $this->encryptionKeyRequirement === $otherRequirements->encryptionKeyRequirement
            && $this->asksPassword === $otherRequirements->asksPassword;
    }
}
